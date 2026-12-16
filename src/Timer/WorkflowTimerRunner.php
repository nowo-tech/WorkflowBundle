<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Timer;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use Nowo\WorkflowBundle\Audit\AfterCommitDispatcher;
use Nowo\WorkflowBundle\Contract\WorkflowSubjectLoaderInterface;
use Nowo\WorkflowBundle\Contract\WorkflowSystemActorInterface;
use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Nowo\WorkflowBundle\Doctrine\ClosedEntityManagerResetter;
use Nowo\WorkflowBundle\Event\WorkflowTimerSkippedEvent;
use Nowo\WorkflowBundle\Exception\WorkflowConflictException;
use Nowo\WorkflowBundle\Model\WorkflowActorRef;
use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;
use Nowo\WorkflowBundle\Model\WorkflowTenant;
use Nowo\WorkflowBundle\Model\WorkflowTimerRunResult;
use Nowo\WorkflowBundle\Model\WorkflowTimerView;
use Nowo\WorkflowBundle\Service\WorkflowApplicator;
use Nowo\WorkflowBundle\Tenancy\TenancyContext;
use Nowo\WorkflowBundle\Util\SubjectClass;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function bin2hex;
use function class_exists;
use function is_a;
use function max;
use function min;
use function random_bytes;
use function usort;

/**
 * The bundle's {@see WorkflowTimersInterface} (since 2.5).
 *
 * {@see runDue()} reads up to `timers.batch_size` due timers that no runner holds, the most overdue first, and for each:
 *
 * 1. leases it for `timers.lease_seconds` with one conditional UPDATE: another worker or replica that read the same
 *    row gets nothing (`contended`); a runner that dies keeps it leased until the lease ends, then another one takes
 *    it over;
 * 2. drops it when it is due longer ago than `timers.max_overdue_hours` (if set), when the subject loader finds no
 *    subject managed by Doctrine, or one whose tenant, reference or class is not the timer's
 *    ({@see WorkflowTimerSkippedEvent});
 * 3. refreshes the subject from its entity manager, then, in one transaction on its connection, applies the transition
 *    as the system actor `system:<timers.actor>` ({@see WorkflowApplicator::applyTimed()}: still in the source place,
 *    the version that runs still has the timer, guards pass, REQ-RUNTIME-003 check of the marking) and flushes that
 *    manager. The timers of the new marking start in the same transaction (on the definitions' connection);
 * 4. a concurrent change of the subject ({@see WorkflowConflictException}, e.g. a person applied a transition at the
 *    same moment) rolls back, gives the timer back and retries it after `timers.retry_after` seconds. An error rolls
 *    back too and retries with an exponential back-off (`retry_after` doubled per attempt, at most a day); a timer that
 *    reached `timers.max_attempts` tries is dropped (reason `failed`). A timer given back waits behind the timers due
 *    before its retry time, so failing rows never hold back healthy ones. The application's entity manager is never
 *    cleared: a manager the failed flush closed is reset, as apply*() does.
 *
 * A workflow without concurrency control (`runtime.concurrency` `none`) cannot tell a person's concurrent transition
 * from its own: its timers are dropped (reason `unsupported_concurrency`, and nowo:workflow:lint lists them).
 *
 * Catch-up after a downtime: every overdue timer fires once, on the next runs, `timers.batch_size` at a time, the most
 * overdue first. Nothing is replayed: a timer belongs to one stay in a place, and the timers of the place the transition
 * leads to count from the moment it fires. With `timers.max_overdue_hours` > 0, a timer overdue by more than that is
 * dropped instead (reason `overdue`).
 *
 * Stateless (the lease owner is drawn per call): safe in FrankenPHP worker mode and in a Messenger worker.
 *
 * @internal hosts use the interface
 */
final readonly class WorkflowTimerRunner implements WorkflowTimersInterface
{
    /** Longest back-off of a failing timer, in seconds. */
    public const MAX_BACKOFF_SECONDS = 86400;

    public function __construct(
        private WorkflowTimerStore $store,
        private WorkflowApplicator $applicator,
        private TimerScheduleSubscriber $scheduler,
        private TenancyContext $tenancy,
        private WorkflowSystemActorInterface $systemActor,
        private WorkflowSubjectLoaderInterface $loader,
        private ?ManagerRegistry $doctrine = null,
        private ?AfterCommitDispatcher $audit = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
        private int $batchSize = 100,
        private int $leaseSeconds = 300,
        private int $retryAfterSeconds = 60,
        private int $maxOverdueHours = 0,
        private string $actor = 'workflow_timer',
        private int $maxAttempts = 5,
    ) {
    }

    public function runDue(?int $limit = null): WorkflowTimerRunResult
    {
        $now   = WorkflowTimerStore::utc($this->now());
        $owner = bin2hex(random_bytes(8));
        $count = ['fired' => 0, 'conflicts' => 0, 'failed' => 0, 'contended' => 0];
        /** @var array<string, int> $skipped */
        $skipped = [];

        foreach ($this->store->due($now, max(1, min($limit ?? $this->batchSize, $this->batchSize))) as $row) {
            if (!$this->store->claim($row->id, $owner, $now, $now->modify('+' . $this->leaseSeconds . ' seconds'))) {
                ++$count['contended'];

                continue;
            }
            try {
                $outcome = $this->fire($row, $now);
            } catch (WorkflowConflictException) {
                $this->store->release($row->id, $owner, $now->modify('+' . $this->retryAfterSeconds . ' seconds'));
                ++$count['conflicts'];

                continue;
            } catch (Throwable $exception) {
                ++$count['failed'];
                // The claim counted this try: $row->attempts is the count before it.
                $attempt = $row->attempts + 1;
                if ($attempt < $this->maxAttempts) {
                    $this->store->release($row->id, $owner, $now->modify('+' . $this->backoff($attempt) . ' seconds'));
                    $this->logger?->error('Workflow timer of "{workflow}" / "{transition}" failed (try {attempt} of {max}); retried later.', ['bundle' => 'NowoWorkflowBundle', 'workflow' => $row->workflowSlug, 'transition' => $row->transition, 'attempt' => $attempt, 'max' => $this->maxAttempts, 'exception' => $exception::class]);

                    continue;
                }
                $this->logger?->error('Workflow timer of "{workflow}" / "{transition}" failed {max} times; dropped.', ['bundle' => 'NowoWorkflowBundle', 'workflow' => $row->workflowSlug, 'transition' => $row->transition, 'max' => $this->maxAttempts, 'exception' => $exception::class]);
                $outcome = WorkflowTimerSkippedEvent::REASON_FAILED;
            }
            $this->store->deleteClaimed($row->id, $owner);
            if ($outcome === WorkflowApplicator::TIMED_FIRED) {
                ++$count['fired'];

                continue;
            }
            $skipped[$outcome] = ($skipped[$outcome] ?? 0) + 1;
            $this->dispatcher?->dispatch(new WorkflowTimerSkippedEvent($row->workflowSlug, $row->transition, $row->subjectClass, $row->subjectRef, $row->tenantKey === '' ? null : $row->tenantKey, $outcome, $row->dueAt, $now));
        }

        return new WorkflowTimerRunResult($count['fired'], $skipped, $count['conflicts'], $count['failed'], $count['contended']);
    }

    public function schedule(object $subject, string $workflowSlug): int
    {
        [$timers, $marking] = $this->applicator->timerState($subject, $workflowSlug);
        $reference          = $this->tenancy->referenceOf($subject, $workflowSlug)
            ?? throw new InvalidArgumentException('The subject has no reference yet (store it first).');

        return $this->scheduler->apply(
            $timers,
            $marking,
            [],
            WorkflowTenant::storageKey($this->tenancy->tenantOf($subject, $workflowSlug)),
            $workflowSlug,
            SubjectClass::real($subject),
            $reference->id,
            $this->now(),
            true,
        );
    }

    public function pending(object $subject, string $workflowSlug): array
    {
        $reference = $this->tenancy->referenceOf($subject, $workflowSlug);
        if (!$reference instanceof WorkflowSubjectRef) {
            return [];
        }
        $views = [];
        foreach ($this->store->forSubject(WorkflowTenant::storageKey($this->tenancy->tenantOf($subject, $workflowSlug)), $workflowSlug, $reference->id) as $row) {
            $views[] = new WorkflowTimerView($row->workflowSlug, $row->transition, $row->enteredAt, $row->dueAt);
        }
        usort($views, static fn (WorkflowTimerView $a, WorkflowTimerView $b): int => $a->dueAt <=> $b->dueAt);

        return $views;
    }

    /**
     * Fires one leased timer.
     *
     * @return string {@see WorkflowApplicator::TIMED_FIRED} or a {@see WorkflowTimerSkippedEvent} reason
     */
    private function fire(WorkflowTimerRow $row, DateTimeImmutable $now): string
    {
        if ($this->maxOverdueHours > 0 && $row->dueAt < $now->modify('-' . $this->maxOverdueHours . ' hours')) {
            return WorkflowTimerSkippedEvent::REASON_OVERDUE;
        }
        $subject = class_exists($row->subjectClass) ? $this->loader->load($row->subjectClass, new WorkflowSubjectRef($row->subjectRef), WorkflowTenant::fromStorageKey($row->tenantKey)) : null;
        /** @var class-string|null $class */
        $class   = $subject !== null ? SubjectClass::real($subject) : null;
        $manager = $class !== null ? $this->doctrine?->getManagerForClass($class) : null;
        if ($subject === null || !$manager instanceof EntityManagerInterface || !$manager->contains($subject)) {
            // A subject its manager does not hold (none, or a detached copy) could not be stored nor checked for a
            // concurrent change (REQ-RUNTIME-003): the loader must return the managed entity.
            return WorkflowTimerSkippedEvent::REASON_NOT_FOUND;
        }
        // The loader is host code: never fire a timer on another tenant's (or another) subject than the one it was
        // started for.
        if (!is_a($subject, $row->subjectClass)
            || WorkflowTenant::storageKey($this->tenancy->tenantOf($subject, $row->workflowSlug)) !== $row->tenantKey
            || $this->tenancy->referenceOf($subject, $row->workflowSlug)?->id !== $row->subjectRef) {
            $this->logger?->warning('Workflow timer of "{workflow}" / "{transition}": the subject loader returned another subject than the timer\'s; dropped.', ['bundle' => 'NowoWorkflowBundle', 'workflow' => $row->workflowSlug, 'transition' => $row->transition]);

            return WorkflowTimerSkippedEvent::REASON_SUBJECT_MISMATCH;
        }
        // The marking the runner checks is the stored one (a long-running worker may hold an old copy).
        $manager->refresh($subject);

        $connection = $manager->getConnection();
        $connection->beginTransaction();
        try {
            $outcome = $this->systemActor->runAs(
                WorkflowActorRef::system($this->actor),
                fn (): string => $this->applicator->applyTimed($subject, $row->workflowSlug, $row->transition),
            );
            if ($outcome !== WorkflowApplicator::TIMED_FIRED) {
                $connection->rollBack();

                return $outcome;
            }
            $manager->flush();
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            ClosedEntityManagerResetter::resetIfClosed($this->doctrine, $manager);

            throw $exception;
        }
        // Committed: the audit events of the transition can go out now.
        $this->audit?->dispatchPending();

        return WorkflowApplicator::TIMED_FIRED;
    }

    /**
     * Seconds before try $attempt + 1 of a failing timer: `retry_after` doubled per failed try, at most a day.
     */
    private function backoff(int $attempt): int
    {
        return (int) min(self::MAX_BACKOFF_SECONDS, $this->retryAfterSeconds * (2 ** min(20, $attempt - 1)));
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock?->now() ?? new DateTimeImmutable();
    }
}
