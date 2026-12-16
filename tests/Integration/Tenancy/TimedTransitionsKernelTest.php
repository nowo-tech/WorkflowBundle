<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Integration\Tenancy;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use LogicException;
use Nowo\WorkflowBundle\Actor\SystemActorScope;
use Nowo\WorkflowBundle\Audit\AfterCommitDispatcher;
use Nowo\WorkflowBundle\Command\RunTimersCommand;
use Nowo\WorkflowBundle\Contract\WorkflowSubjectLoaderInterface;
use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Entity\WorkflowPlace;
use Nowo\WorkflowBundle\Entity\WorkflowTimer;
use Nowo\WorkflowBundle\Entity\WorkflowTransition;
use Nowo\WorkflowBundle\Enum\WorkflowTimerUnit;
use Nowo\WorkflowBundle\Event\WorkflowTimerSkippedEvent;
use Nowo\WorkflowBundle\Event\WorkflowTransitionAppliedEvent;
use Nowo\WorkflowBundle\Model\WorkflowActorRef;
use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;
use Nowo\WorkflowBundle\Model\WorkflowTenant;
use Nowo\WorkflowBundle\Model\WorkflowTimerView;
use Nowo\WorkflowBundle\Service\DatabaseMetadataStore;
use Nowo\WorkflowBundle\Tenancy\TenancyContext;
use Nowo\WorkflowBundle\Tests\Integration\Tenancy\Domain\LeaveRequest;
use Nowo\WorkflowBundle\Tests\Support\RecordingLogger;
use Nowo\WorkflowBundle\Tests\Support\Tenancy\HostSubjectLoader;
use Nowo\WorkflowBundle\Timer\RunDueWorkflowTimers;
use Nowo\WorkflowBundle\Timer\RunDueWorkflowTimersHandler;
use Nowo\WorkflowBundle\Timer\TimerScheduleSubscriber;
use Nowo\WorkflowBundle\Timer\WorkflowTimerRow;
use Nowo\WorkflowBundle\Timer\WorkflowTimerRunner;
use Nowo\WorkflowBundle\Timer\WorkflowTimerStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\Event\EnteredEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Metadata\InMemoryMetadataStore;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\Workflow;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_map;
use function json_encode;
use function ksort;
use function sys_get_temp_dir;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.5: timed transitions (due time from the stored entry time, UTC), fired once by the system actor with several
 * runners, catch-up after a downtime, stale / blocked / missing / overdue timers, conflicts with a person.
 */
final class TimedTransitionsKernelTest extends TestCase
{
    use TenancyKernelSupport;

    private ?TenancyTestKernel $kernel = null;

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . TenancyTestKernel::CACHE_ROOT);
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    #[Test]
    public function aTimerFiresOnceAfterItsDelayAsTheSystemActor(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));

        self::applicator($kernel)->apply($leave, 'leave', 'submit');
        self::assertSame('submitted', $leave->getStatus());

        $pending = $this->timers($kernel)->pending($leave, 'leave');
        self::assertSame(['escalate', 'expire'], array_map(static fn (WorkflowTimerView $view): string => $view->transition, $pending), 'soonest first');
        self::assertSame('leave', $pending[0]->workflowSlug);
        self::assertSame('2026-01-05 09:00:00', $pending[0]->enteredAt->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-05 21:00:00', $pending[0]->dueAt->format('Y-m-d H:i:s'), 'escalate: 12 hours');
        self::assertSame('2026-01-08 09:00:00', $pending[1]->dueAt->format('Y-m-d H:i:s'), 'expire: 3 days');
        self::assertSame('UTC', $pending[1]->dueAt->getTimezone()->getName());

        // Not due yet.
        self::clock($kernel)->sleep(11 * 3600);
        self::assertSame(0, $this->timers($kernel)->runDue()->fired);

        // escalate is due: the subject leaves "submitted" (expire stops), "escalated" starts close (2 days from now).
        self::clock($kernel)->sleep(3600);
        self::assertSame(1, $this->timers($kernel)->runDue()->fired);
        $leave = $this->reload($kernel, $leave);
        self::assertSame('escalated', $leave->getStatus());
        $pending = $this->timers($kernel)->pending($leave, 'leave');
        self::assertSame(['close'], array_map(static fn (WorkflowTimerView $view): string => $view->transition, $pending));
        self::assertSame('2026-01-07 21:00:00', $pending[0]->dueAt->format('Y-m-d H:i:s'));

        self::clock($kernel)->sleep(2 * 86400);
        self::assertSame(1, $this->timers($kernel)->runDue()->fired);
        $leave = $this->reload($kernel, $leave);
        self::assertSame('rejected', $leave->getStatus());
        self::assertSame([], $this->timers($kernel)->pending($leave, 'leave'));
        self::assertSame(0, $this->timers($kernel)->runDue()->fired, 'fires once');
        self::assertSame(0, $this->store($kernel)->count());

        $events = self::audit($kernel)->events;
        self::assertSame(['submit', 'escalate', 'close'], array_map(static fn (WorkflowTransitionAppliedEvent $e): string => $e->transition, $events));
        self::assertSame([false, true, true], array_map(static fn (WorkflowTransitionAppliedEvent $e): bool => $e->timed, $events));
        self::assertSame([false, true, true], array_map(static fn (WorkflowTransitionAppliedEvent $e): bool => $e->systemActor, $events));
        self::assertSame('system:workflow_timer', $events[2]->actorRef);
        self::assertTrue($events[2]->automatic);
        self::assertSame('org-a', $events[2]->tenant);
        self::assertNull(self::service($kernel, SystemActorScope::class, 'test.' . SystemActorScope::class)->current(), 'nothing kept after the run');
    }

    #[Test]
    public function twoRunnersNeverFireTheSameTimer(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));
        self::applicator($kernel)->apply($leave, 'leave', 'submit');
        self::clock($kernel)->sleep(13 * 3600);

        $store = $this->store($kernel);
        $now   = self::clock($kernel)->now();
        $rows  = $store->due($now, 10);
        self::assertCount(1, $rows);

        // Worker A leases the row it read; worker B read the same row and gets nothing.
        self::assertTrue($store->claim($rows[0]->id, 'worker-a', $now, $now->modify('+300 seconds')));
        self::assertFalse($store->claim($rows[0]->id, 'worker-b', $now, $now->modify('+300 seconds')));
        self::assertSame([], $store->due($now, 10), 'a leased timer is not due for others');
        self::assertSame(0, $this->timers($kernel)->runDue()->fired);

        // Worker A died: once the lease ends another runner takes it over, exactly once.
        self::clock($kernel)->sleep(301);
        self::assertSame(1, $this->timers($kernel)->runDue()->fired);
        self::assertSame(0, $this->timers($kernel)->runDue()->fired);
        self::assertSame(0, $store->deleteClaimed($rows[0]->id, 'worker-a'), 'the dead worker cannot delete it any more');
        self::assertCount(2, self::audit($kernel)->events);
    }

    #[Test]
    public function aRunnerThatLosesTheClaimCountsItAsContended(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $gone = self::persistLeave($kernel, new LeaveRequest('leave-gone', 'org-a', 5));
        self::applicator($kernel)->apply($gone, 'leave', 'submit');
        self::clock($kernel)->sleep(60);
        self::applicator($kernel)->apply(self::persistLeave($kernel, new LeaveRequest('leave-2', 'org-a', 5)), 'leave', 'submit');
        self::hostManager($kernel)->remove($gone);
        self::hostManager($kernel)->flush();
        self::clock($kernel)->sleep(13 * 3600);

        // While this runner handles the first row, another worker leases the second one (read by both).
        $store  = $this->store($kernel);
        $events = new EventDispatcher();
        $events->addListener(WorkflowTimerSkippedEvent::class, static function () use ($store, $kernel): void {
            $now = self::clock($kernel)->now();
            foreach ($store->due($now, 10) as $row) {
                $store->claim($row->id, 'other-worker', $now, $now->modify('+300 seconds'));
            }
        });
        $result = $this->runner($kernel, dispatcher: $events)->runDue();
        self::assertSame([0, 1, ['not_found' => 1]], [$result->fired, $result->contended, $result->skipped]);
    }

    #[Test]
    public function afterADowntimeOverdueTimersFireInBatchesMostOverdueFirst(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        foreach ([1, 2, 3, 4] as $i) {
            self::applicator($kernel)->apply(self::persistLeave($kernel, new LeaveRequest('leave-' . $i, 'org-a', 5)), 'leave', 'submit');
            self::clock($kernel)->sleep(60);
        }
        // Down for a week: escalate and expire of the 4 subjects are overdue; batch_size is 3.
        self::clock($kernel)->sleep(7 * 86400);

        self::assertSame(3, $this->timers($kernel)->runDue(50)->fired, 'never more than batch_size');
        self::assertSame(['submit', 'submit', 'submit', 'submit', 'escalate', 'escalate', 'escalate'], array_map(static fn (WorkflowTransitionAppliedEvent $e): string => $e->transition, self::audit($kernel)->events), 'most overdue first');
        self::assertSame(['escalated', 'escalated', 'escalated', 'submitted'], array_map(static fn (int $i): ?string => self::findLeave($kernel, 'leave-' . $i)?->getStatus(), [1, 2, 3, 4]));
        self::assertSame(1, $this->timers($kernel)->runDue(1)->fired, 'a lower limit');
        // Each overdue stay fired once (expire stopped with the stay); the next stay counts from the catch-up.
        self::assertSame(0, $this->timers($kernel)->runDue()->fired);
        self::clock($kernel)->sleep(2 * 86400);
        self::assertSame(3, $this->timers($kernel)->runDue()->fired);
        self::assertSame(1, $this->timers($kernel)->runDue()->fired);
        self::assertSame(['rejected', 'rejected', 'rejected', 'rejected'], array_map(static fn (int $i): ?string => self::findLeave($kernel, 'leave-' . $i)?->getStatus(), [1, 2, 3, 4]));
    }

    #[Test]
    public function aTimerTooLateIsDroppedWithMaxOverdueHours(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));
        self::applicator($kernel)->apply($leave, 'leave', 'submit');
        self::clock($kernel)->sleep(3 * 86400 + 2 * 3600);

        $events = new EventDispatcher();
        $skips  = [];
        $events->addListener(WorkflowTimerSkippedEvent::class, static function (WorkflowTimerSkippedEvent $event) use (&$skips): void {
            $skips[] = $event;
        });
        // escalate is 2 days 14 hours late (dropped), expire 2 hours (fired).
        $result = $this->runner($kernel, dispatcher: $events, maxOverdueHours: 24)->runDue();
        self::assertSame(1, $result->fired);
        self::assertSame(['overdue' => 1], $result->skipped);
        self::assertSame(1, $result->skippedTotal());
        self::assertCount(1, $skips);
        self::assertSame(['escalate', 'overdue', 'org-a', 'leave-1', 'leave', LeaveRequest::class], [$skips[0]->transition, $skips[0]->reason, $skips[0]->tenant, $skips[0]->subjectRef, $skips[0]->workflowSlug, $skips[0]->subjectClass]);
        self::assertSame('2026-01-05 21:00:00', $skips[0]->dueAt->format('Y-m-d H:i:s'));
        self::assertSame('rejected', $this->reload($kernel, $leave)->getStatus());
    }

    #[Test]
    public function staleBlockedAndMissingTimersAreDropped(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        // Blocked: escalate needs days > 1, expire days > 2.
        $short = self::persistLeave($kernel, new LeaveRequest('leave-short', 'org-a', 1));
        self::applicator($kernel)->apply($short, 'leave', 'submit');
        // Missing: the subject is gone when the timer is due.
        $gone = self::persistLeave($kernel, new LeaveRequest('leave-gone', 'org-a', 5));
        self::applicator($kernel)->apply($gone, 'leave', 'submit');
        self::hostManager($kernel)->remove($gone);
        self::hostManager($kernel)->flush();
        // Stale: the subject left the place without the workflow (a direct write); its timer rows stay behind.
        self::applicator($kernel)->apply(self::persistLeave($kernel, new LeaveRequest('leave-moved', 'org-a', 5)), 'leave', 'submit');
        self::hostManager($kernel)->getConnection()->executeStatement("UPDATE host_leave_request SET status = 'approved' WHERE uuid = 'leave-moved'");

        self::clock($kernel)->sleep(13 * 3600);
        self::assertSame(['blocked' => 1, 'not_found' => 1, 'stale' => 1], $this->sorted($this->timers($kernel)->runDue()->skipped));
        self::clock($kernel)->sleep(3 * 86400);
        self::assertSame(['blocked' => 1, 'not_found' => 1, 'stale' => 1], $this->sorted($this->timers($kernel)->runDue()->skipped));
        self::assertSame('submitted', $this->reload($kernel, $short)->getStatus(), 'a blocked timer is not retried');
        self::assertSame(0, $this->store($kernel)->count());
    }

    #[Test]
    public function aPersonAndTheRunnerAtTheSameTimeConflictAndTheRunnerRetries(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));
        self::applicator($kernel)->apply($leave, 'leave', 'submit');
        self::clock($kernel)->sleep(13 * 3600);

        // A person approves the subject right after the runner refreshed it (REQ-RUNTIME-003).
        $events   = self::hostManager($kernel)->getEventManager();
        $listener = new class(self::hostManager($kernel)->getConnection()) {
            public bool $armed = true;

            public function __construct(private readonly Connection $connection)
            {
            }

            public function postLoad(PostLoadEventArgs $args): void
            {
                if ($this->armed && $args->getObject() instanceof LeaveRequest) {
                    $this->armed = false;
                    $this->connection->executeStatement("UPDATE host_leave_request SET status = 'approved' WHERE uuid = 'leave-1'");
                }
            }
        };
        $events->addEventListener([Events::postLoad], $listener);
        $result = $this->timers($kernel)->runDue();
        $events->removeEventListener([Events::postLoad], $listener);
        self::assertSame([0, 1], [$result->fired, $result->conflicts]);
        self::assertSame([], $this->store($kernel)->due(self::clock($kernel)->now(), 10), 'held back for retry_after');
        self::assertSame(0, self::hostManager($kernel)->getConnection()->getTransactionNestingLevel(), 'rolled back');

        // Retried after retry_after with the stored subject: it left the place, the timer is stale.
        self::clock($kernel)->sleep(61);
        $retry = $this->timers($kernel)->runDue();
        self::assertSame([0, ['stale' => 1]], [$retry->fired, $retry->skipped]);
        self::assertSame('approved', self::findLeave($kernel, 'leave-1')?->getStatus());
    }

    #[Test]
    public function subjectsWithoutAReferenceAndMalformedDataAreHarmless(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));

        // No reference port: nothing pending, and schedule() asks the host to store the subject first.
        $runner = $this->runner($kernel, tenancy: new TenancyContext());
        self::assertSame([], $runner->pending($leave, 'leave'));
        try {
            $runner->schedule($leave, 'leave');
            self::fail('schedule() needs a reference');
        } catch (InvalidArgumentException) {
        }

        // The subscriber ignores other workflows and malformed timers, and waits for a reference.
        $logger     = new RecordingLogger();
        $subscriber = new TimerScheduleSubscriber($this->store($kernel), new TenancyContext(), self::clock($kernel), $logger);
        $entered    = static function (array $metadata) use ($leave): EnteredEvent {
            $transition = new Transition('submit', 'requested', 'submitted');
            $definition = new Definition(['requested', 'submitted'], [$transition], 'requested', new InMemoryMetadataStore($metadata));

            return new EnteredEvent($leave, new Marking(['submitted' => 1]), $transition, new Workflow($definition));
        };
        $subscriber->onEntered($entered([]));
        $subscriber->onEntered($entered([DatabaseMetadataStore::BUNDLE_MARKER => true, DatabaseMetadataStore::TIMERS => ['bad' => 'x', 'worse' => ['from' => 'submitted']]]));
        self::assertSame([], $logger->records);
        $subscriber->onEntered($entered([DatabaseMetadataStore::BUNDLE_MARKER => true, DatabaseMetadataStore::TIMERS => ['escalate' => ['from' => ['submitted', 'submitted', 1], 'seconds' => 60, 'any' => true]]]));
        self::assertStringContainsString('has no reference yet', json_encode($logger->records, JSON_THROW_ON_ERROR));
        self::assertSame(['escalate' => ['from' => ['submitted'], 'seconds' => 60, 'any' => true]], TimerScheduleSubscriber::timers(['escalate' => ['from' => ['submitted', 'submitted', 1], 'seconds' => 60, 'any' => true], 7 => []]));

        // Inside a host transaction a duplicate is rolled back to its savepoint, the transaction goes on.
        $store   = $this->store($kernel);
        $manager = self::service($kernel, ManagerRegistry::class, 'doctrine')->getManagerForClass(WorkflowTimer::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $connection = $manager->getConnection();
        $now        = self::clock($kernel)->now();
        $connection->transactional(static function () use ($store, $now): void {
            $store->put('org-a', 'leave', LeaveRequest::class, 'leave-9', 'escalate', $now, $now);
            $store->put('org-a', 'leave', LeaveRequest::class, 'leave-9', 'escalate', $now, $now);
        });
        self::assertCount(1, $store->forSubject('org-a', 'leave', 'leave-9'));

        // A concurrent insert of the same timer (unique key) is rolled back to the savepoint and ignored; any other
        // error is rolled back too and rethrown.
        $inSavepoint = new ReflectionMethod(WorkflowTimerStore::class, 'inSavepoint');
        $copy        = 'INSERT INTO workflow_timer (tenant_key, workflow_slug, subject_class, subject_ref, transition_name, entered_at, due_at, attempts)'
            . ' SELECT tenant_key, workflow_slug, subject_class, subject_ref, transition_name, entered_at, due_at, attempts FROM workflow_timer';
        $connection->transactional(static function () use ($inSavepoint, $store, $connection, $copy): void {
            $inSavepoint->invoke($store, static fn (): int => (int) $connection->executeStatement($copy));
            try {
                $inSavepoint->invoke($store, static fn (): never => throw new RuntimeException('write failed'));
                self::fail('rethrown');
            } catch (RuntimeException $exception) {
                self::assertSame('write failed', $exception->getMessage());
            }
        });
        self::assertCount(1, $store->forSubject('org-a', 'leave', 'leave-9'));

        // A row that does not have the expected shape is skipped.
        $rows = new ReflectionMethod(WorkflowTimerStore::class, 'rows');
        self::assertSame([], $rows->invoke($store, [['timer_id' => 'x', 'timer_tenant' => null]]));
    }

    #[Test]
    public function aDetachedSubjectIsDroppedAsNotFound(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));
        self::applicator($kernel)->apply($leave, 'leave', 'submit');
        self::clock($kernel)->sleep(13 * 3600);

        // A copy its manager does not hold could neither be stored nor checked for a concurrent change.
        self::hostManager($kernel)->detach($leave);
        $detached = new class($leave) implements WorkflowSubjectLoaderInterface {
            public function __construct(private readonly object $subject)
            {
            }

            public function load(string $subjectClass, WorkflowSubjectRef $reference, ?WorkflowTenant $tenant): object
            {
                return $this->subject;
            }
        };
        $result = $this->runner($kernel, loader: $detached)->runDue();
        self::assertSame([0, ['not_found' => 1]], [$result->fired, $result->skipped]);
        self::assertSame('submitted', self::findLeave($kernel, 'leave-1')?->getStatus());
    }

    #[Test]
    public function anUnexpectedErrorIsRetriedAndLoggedWithoutDetails(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));
        self::applicator($kernel)->apply($leave, 'leave', 'submit');
        self::clock($kernel)->sleep(13 * 3600);

        $failing = new class implements WorkflowSubjectLoaderInterface {
            public function load(string $subjectClass, WorkflowSubjectRef $reference, ?WorkflowTenant $tenant): ?object
            {
                throw new RuntimeException('secret detail');
            }
        };
        $logger = self::service($kernel, RecordingLogger::class, 'logger');
        $result = $this->runner($kernel, loader: $failing)->runDue();
        self::assertSame(1, $result->failed);
        self::assertStringNotContainsString('secret detail', json_encode($logger->records, JSON_THROW_ON_ERROR));
        self::assertSame('submitted', $this->reload($kernel, $leave)->getStatus());

        // The command fires it once it may be retried.
        self::clock($kernel)->sleep(61);
        $tester = new CommandTester(new RunTimersCommand($this->timers($kernel)));
        self::assertSame(0, $tester->execute(['--limit' => '5']));
        self::assertStringContainsString('Fired: 1, skipped: 0, conflicts: 0, failed: 0', $tester->getDisplay());
    }

    #[Test]
    public function aFailingTimerBacksOffQueuesBehindHealthyOnesAndIsDroppedAfterMaxAttempts(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $first = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));
        self::applicator($kernel)->apply($first, 'leave', 'submit');
        self::clock($kernel)->sleep(30);
        $second = self::persistLeave($kernel, new LeaveRequest('leave-2', 'org-a', 5));
        self::applicator($kernel)->apply($second, 'leave', 'submit');

        $failing = new class implements WorkflowSubjectLoaderInterface {
            public function load(string $subjectClass, WorkflowSubjectRef $reference, ?WorkflowTenant $tenant): object
            {
                throw new RuntimeException('poison');
            }
        };
        $reasons    = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkflowTimerSkippedEvent::class, static function (WorkflowTimerSkippedEvent $event) use (&$reasons): void {
            $reasons[] = $event->subjectRef . ':' . $event->reason;
        });
        $runner = $this->runner($kernel, loader: $failing, dispatcher: $dispatcher, maxAttempts: 3);
        $store  = $this->store($kernel);

        // 12 h after leave-1 entered "submitted" only its escalation is due: try 1 fails, retried after retry_after.
        self::clock($kernel)->sleep(12 * 3600 - 20);
        self::assertSame([1, []], [$runner->runDue(1)->failed, $reasons]);

        // Once both are due, the healthy timer (due before leave-1's retry time) comes first.
        self::clock($kernel)->sleep(70);
        self::assertSame(['leave-2', 'leave-1'], array_map(static fn (WorkflowTimerRow $row): string => $row->subjectRef, $store->due(self::clock($kernel)->now(), 10)));
        self::assertSame(2, $runner->runDue()->failed, 'try 2 of leave-1 (back-off 120 s), try 1 of leave-2 (60 s)');

        // Back-off: leave-1 waits 120 s now, not 60.
        self::clock($kernel)->sleep(61);
        self::assertSame(['leave-2'], array_map(static fn (WorkflowTimerRow $row): string => $row->subjectRef, $store->due(self::clock($kernel)->now(), 10)));
        self::clock($kernel)->sleep(60);

        // Try 3 of leave-1 reaches max_attempts: dropped (reason failed), never retried.
        $result = $runner->runDue();
        self::assertSame([2, ['failed' => 1]], [$result->failed, $result->skipped]);
        self::assertSame(['leave-1:failed'], $reasons);
        self::assertSame(['expire'], array_map(static fn (WorkflowTimerRow $row): string => $row->transition, $store->forSubject('org-a', 'leave', 'leave-1')), 'the escalation is gone, the 3-day expiry still runs');
    }

    #[Test]
    public function aLoaderThatReturnsAnotherSubjectIsRefused(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));
        self::applicator($kernel)->apply($leave, 'leave', 'submit');
        $other = self::persistLeave($kernel, new LeaveRequest('leave-9', 'org-b', 5));
        self::clock($kernel)->sleep(13 * 3600);

        // The loader gets the timer's tenant; a host bug that returns another tenant's subject fires nothing.
        $loader = new class($other) implements WorkflowSubjectLoaderInterface {
            /** @var list<string|null> */
            public array $tenants = [];

            public function __construct(private readonly object $subject)
            {
            }

            public function load(string $subjectClass, WorkflowSubjectRef $reference, ?WorkflowTenant $tenant): object
            {
                $this->tenants[] = $tenant?->key;

                return $this->subject;
            }
        };
        $result = $this->runner($kernel, loader: $loader)->runDue();
        self::assertSame([0, ['subject_mismatch' => 1]], [$result->fired, $result->skipped]);
        self::assertSame(['org-a'], $loader->tenants);
        self::assertSame(['submitted', 'requested'], [self::findLeave($kernel, 'leave-1')?->getStatus(), self::findLeave($kernel, 'leave-9')?->getStatus()]);
        self::assertStringContainsString('another subject', json_encode(self::service($kernel, RecordingLogger::class, 'logger')->records, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aWorkflowWithoutConcurrencyControlRefusesTimers(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers-no-concurrency');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));
        self::applicator($kernel)->apply($leave, 'leave', 'submit');
        self::clock($kernel)->sleep(13 * 3600);

        $result = $this->timers($kernel)->runDue();
        self::assertSame([0, ['unsupported_concurrency' => 1]], [$result->fired, $result->skipped]);
        self::assertSame('submitted', self::findLeave($kernel, 'leave-1')?->getStatus());

        // nowo:workflow:lint lists every timed transition of that workflow.
        $lint = new CommandTester((new Application($kernel))->find('nowo:workflow:lint'));
        self::assertSame(Command::FAILURE, $lint->execute([]));
        self::assertStringContainsString('runs with runtime.concurrency "none"', $lint->getDisplay());
    }

    #[Test]
    public function scheduleStartsTheTimersOfAStoredMarkingAndForgetRemovesThem(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = new LeaveRequest('leave-1', 'org-a', 5);
        $leave->setStatus('submitted');
        self::persistLeave($kernel, $leave);
        self::assertSame([], $this->timers($kernel)->pending($leave, 'leave'), 'stored without the workflow');

        self::assertSame(2, $this->timers($kernel)->schedule($leave, 'leave'));
        $due = $this->timers($kernel)->pending($leave, 'leave')[0]->dueAt;
        self::clock($kernel)->sleep(3600);
        self::assertSame(2, $this->timers($kernel)->schedule($leave, 'leave'), 'idempotent');
        self::assertEquals($due, $this->timers($kernel)->pending($leave, 'leave')[0]->dueAt, 'a running timer keeps its due time');

        self::versioning($kernel)->forgetSubject(new WorkflowSubjectRef('leave-1'), new WorkflowTenant('org-a'));
        self::assertSame([], $this->timers($kernel)->pending($leave, 'leave'));

        // The Messenger handler runs the due timers too.
        (new RunDueWorkflowTimersHandler($this->timers($kernel)))(new RunDueWorkflowTimers(2));
        self::assertSame(2, (new RunDueWorkflowTimers(2))->limit);
    }

    #[Test]
    public function conditionsSeeTheSystemActorAndPeopleCannotPretend(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedTimedTemplate($kernel);
        $leave = self::persistLeave($kernel, new LeaveRequest('leave-1', 'org-a', 5));
        self::applicator($kernel)->apply($leave, 'leave', 'submit');

        // expire requires system_actor == true: a person cannot apply it by hand.
        self::assertFalse(self::applicator($kernel)->can($leave, 'leave', 'expire'));
        $scope = self::service($kernel, SystemActorScope::class, 'test.' . SystemActorScope::class);
        self::assertTrue($scope->runAs(WorkflowActorRef::system('import'), static fn (): bool => self::applicator($kernel)->can($leave, 'leave', 'expire')));
        self::assertSame('system:import', $scope->runAs(WorkflowActorRef::system('import'), static fn (): ?string => self::service($kernel, TenancyContext::class, 'test.' . TenancyContext::class)->currentActor()?->id));
    }

    private function seedTimedTemplate(TenancyTestKernel $kernel): WorkflowDefinition
    {
        $definition = new WorkflowDefinition('Leave approval', 'leave', 'requested', LeaveRequest::class);
        foreach (['requested', 'submitted', 'escalated', 'approved', 'rejected'] as $index => $place) {
            $definition->addPlace(new WorkflowPlace($place, null, $index));
        }
        $definition->addTransition(new WorkflowTransition('submit', ['requested'], ['submitted']));
        $definition->addTransition((new WorkflowTransition('approve', ['submitted'], ['approved']))->setGuardPermission('leave.approve'));
        $definition->addTransition((new WorkflowTransition('escalate', ['submitted'], ['escalated']))->setTimer(12, WorkflowTimerUnit::Hours)->setGuardExpression('days > 1'));
        $definition->addTransition((new WorkflowTransition('expire', ['submitted'], ['rejected']))->setTimer(3)->setGuardExpression('system_actor == true and days > 2'));
        $definition->addTransition((new WorkflowTransition('close', ['escalated'], ['rejected']))->setTimer(2));
        self::repository($kernel)->save($definition);

        return $definition;
    }

    private function timers(TenancyTestKernel $kernel): WorkflowTimersInterface
    {
        return self::service($kernel, WorkflowTimersInterface::class, 'test.' . WorkflowTimersInterface::class);
    }

    private function store(TenancyTestKernel $kernel): WorkflowTimerStore
    {
        return self::service($kernel, WorkflowTimerStore::class, 'test.' . WorkflowTimerStore::class);
    }

    private static function clock(TenancyTestKernel $kernel): MockClock
    {
        return self::service($kernel, MockClock::class, 'clock');
    }

    private function runner(TenancyTestKernel $kernel, ?WorkflowSubjectLoaderInterface $loader = null, ?EventDispatcherInterface $dispatcher = null, int $maxOverdueHours = 0, ?TenancyContext $tenancy = null, int $maxAttempts = 5): WorkflowTimerRunner
    {
        $doctrine = self::service($kernel, ManagerRegistry::class, 'doctrine');

        return new WorkflowTimerRunner(
            $this->store($kernel),
            self::applicator($kernel),
            self::service($kernel, TimerScheduleSubscriber::class, 'test.' . TimerScheduleSubscriber::class),
            $tenancy ?? self::service($kernel, TenancyContext::class, 'test.' . TenancyContext::class),
            self::service($kernel, SystemActorScope::class, 'test.' . SystemActorScope::class),
            $loader ?? new HostSubjectLoader($doctrine),
            $doctrine,
            self::service($kernel, AfterCommitDispatcher::class, 'test.' . AfterCommitDispatcher::class),
            $dispatcher,
            self::clock($kernel),
            self::service($kernel, RecordingLogger::class, 'logger'),
            maxOverdueHours: $maxOverdueHours,
            maxAttempts: $maxAttempts,
        );
    }

    /**
     * @param array<string, int> $skipped
     *
     * @return array<string, int>
     */
    private function sorted(array $skipped): array
    {
        ksort($skipped);

        return $skipped;
    }

    private function reload(TenancyTestKernel $kernel, LeaveRequest $leave): LeaveRequest
    {
        return self::findLeave($kernel, $leave->getUuid()) ?? throw new LogicException('Leave gone.');
    }

    private static function findLeave(TenancyTestKernel $kernel, string $uuid): ?LeaveRequest
    {
        $manager = self::hostManager($kernel);
        $leave   = $manager->getRepository(LeaveRequest::class)->findOneBy(['uuid' => $uuid]);
        if ($leave instanceof LeaveRequest) {
            $manager->refresh($leave);
        }

        return $leave;
    }
}
