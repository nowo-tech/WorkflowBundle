<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use LogicException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\TransientFailureClassifier;
use Nowo\WorkflowBundle\Audit\AfterCommitDispatcher;
use Nowo\WorkflowBundle\Concurrency\SubjectMarkingGuard;
use Nowo\WorkflowBundle\Concurrency\WorkflowConcurrencyPolicy;
use Nowo\WorkflowBundle\Contract\WorkflowRuntimeInterface;
use Nowo\WorkflowBundle\Doctrine\ClosedEntityManagerResetter;
use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Enum\WorkflowConcurrencyMode;
use Nowo\WorkflowBundle\Enum\WorkflowPinMode;
use Nowo\WorkflowBundle\Enum\WorkflowType;
use Nowo\WorkflowBundle\Exception\WorkflowConflictException;
use Nowo\WorkflowBundle\Exception\WorkflowNotFoundException;
use Nowo\WorkflowBundle\Exception\WorkflowTransitionBlockedException;
use Nowo\WorkflowBundle\Model\WorkflowContext;
use Nowo\WorkflowBundle\Model\WorkflowMarkingView;
use Nowo\WorkflowBundle\Model\WorkflowPinResult;
use Nowo\WorkflowBundle\Repository\WorkflowDefinitionRepository;
use Nowo\WorkflowBundle\Tenancy\WorkflowDefinitionLocator;
use Nowo\WorkflowBundle\Timer\TimerScheduleSubscriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\Exception\UndefinedTransitionException;
use Symfony\Component\Workflow\MarkingStore\MethodMarkingStore;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\WorkflowInterface;
use Throwable;

use function array_intersect;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function is_a;
use function sort;
use function sprintf;

/**
 * Applies database-backed workflow transitions to domain subjects.
 *
 * The Symfony workflow events (leave, transition, enter, entered, completed, announce) are dispatched inside
 * WorkflowInterface::apply(), so their listeners run before the flush of this applicator: do not publish anything
 * that must only happen once the transition is persisted from a completed / announce listener.
 */
final class WorkflowApplicator
{
    /** Workflow context flag of a transition applied automatically (since 1.15). */
    public const CONTEXT_AUTOMATIC = 'nowo_workflow_automatic';

    /** Workflow context flag of a transition applied by the timer runner (since 2.5). */
    public const CONTEXT_TIMER = 'nowo_workflow_timer';

    /** {@see applyTimed()} outcome: the transition was applied. */
    public const TIMED_FIRED = 'fired';

    /** {@see applyTimed()} outcome: the subject left the source place, or the version that runs has no such timer. */
    public const TIMED_STALE = 'stale';

    /** {@see applyTimed()} outcome: a guard (permission or condition) blocks the transition. */
    public const TIMED_BLOCKED = 'blocked';

    /**
     * {@see applyTimed()} outcome: the workflow runs without concurrency control (`runtime.concurrency` `none`), so a
     * timer could overwrite a person's concurrent transition; timers refuse it.
     */
    public const TIMED_UNSUPPORTED = 'unsupported_concurrency';

    /**
     * Creates the applicator with the registry, repository, resolver and entity manager.
     *
     * With $flushAfterApply false (config nowo_workflow.runtime.flush_after_apply, the default since 2.0) apply*() only
     * changes the marking of the subject and leaves persisting it to the caller; true flushes the application's
     * entity manager after each transition (the 1.x default, kept as an explicit choice). Since 2.0 $registry is the
     * built-in registry (the 1.x registry port was removed).
     */
    public function __construct(
        private readonly DatabaseWorkflowRegistry $registry,
        private readonly WorkflowDefinitionRepository $definitionRepository,
        private readonly WorkflowResolver $resolver,
        private readonly EntityManagerInterface $entityManager,
        private readonly ?ManagerRegistry $managerRegistry = null,
        private readonly bool $flushAfterApply = false,
        private readonly ?WorkflowDefinitionLocator $locator = null,
        private readonly ?DatabaseWorkflowRegistry $databaseRegistry = null,
        private readonly ?AfterCommitDispatcher $audit = null,
        private readonly int $maxAutomaticTransitions = 10,
        private readonly ?LoggerInterface $logger = null,
        ?WorkflowConcurrencyPolicy $concurrency = null,
        ?SubjectMarkingGuard $markingGuard = null,
    ) {
        $this->concurrency  = $concurrency ?? new WorkflowConcurrencyPolicy();
        $this->markingGuard = $markingGuard ?? new SubjectMarkingGuard($entityManager, $managerRegistry);
    }

    private readonly WorkflowConcurrencyPolicy $concurrency;

    private readonly SubjectMarkingGuard $markingGuard;

    /**
     * Applies the automatic transitions the subject can take now, one after the other (since 1.15), and flushes when
     * one was applied (only when runtime.flush_after_apply is true). Idempotent: a subject with no enabled automatic
     * transition is left untouched. Loop-safe: it stops when a marking repeats or after
     * `guards.max_automatic_transitions` steps.
     *
     * Call it after creating a subject whose initial place has an automatic transition; apply*() runs it already.
     * A definition with no automatic transition returns [] at once. Otherwise, since 1.20, it runs under the workflow's
     * concurrency control like apply*().
     *
     * @throws WorkflowConflictException when a concurrent write changed the subject (since 1.20; nothing committed)
     *
     * @return list<string> the transitions applied, in order
     */
    public function applyAutomaticTransitions(object $subject, ?string $workflowSlug = null): array
    {
        $definition = $workflowSlug !== null ? $this->definitionFor($subject, $workflowSlug) : $this->resolveDefinitionForSubject($subject);
        $this->assertSubjectSupported($subject, $definition);
        $definition = $this->locator?->ensurePinned($subject, $definition) ?? $definition;
        if (!$this->hasAutomatic($definition)) {
            // Nothing can run: no transaction, no lock, no flush (as in 1.19).
            return [];
        }
        $workflow = $this->workflowFor($definition);

        return $this->writeUnit($subject, $definition, function () use ($definition, $workflow, $subject): array {
            $applied = $this->runAutomatic($definition, $workflow, $subject);

            return [$applied !== [], $applied];
        });
    }

    /**
     * Applies a transition with the workflow of the given slug and, when runtime.flush_after_apply is true, flushes.
     *
     * @throws WorkflowNotFoundException
     * @throws WorkflowTransitionBlockedException when the marking or a guard listener blocks the transition
     * @throws InvalidArgumentException when the subject is not supported or the transition is not defined
     * @throws WorkflowConflictException when a concurrent write changed the subject (since 1.20; nothing committed)
     */
    public function apply(object $subject, string $workflowSlug, string $transitionName): void
    {
        $this->applyWithDefinition($subject, $this->definitionFor($subject, $workflowSlug), $transitionName);
    }

    /**
     * Same as {@see apply()}, returning the automatic transitions applied after it, in order (since 1.15).
     *
     * @throws WorkflowNotFoundException
     * @throws WorkflowTransitionBlockedException when the marking or a guard listener blocks the transition
     * @throws InvalidArgumentException when the subject is not supported or the transition is not defined
     *
     * @return list<string>
     */
    public function applyWithAutomatic(object $subject, string $workflowSlug, string $transitionName): array
    {
        return $this->applyWithDefinition($subject, $this->definitionFor($subject, $workflowSlug), $transitionName);
    }

    /**
     * Applies a timed transition whose delay elapsed (since 2.5, used by the timer runner), then the automatic
     * transitions that follow, under the workflow's concurrency control like apply*().
     *
     * The subject must still be in the transition's source place(s) and the version that runs (its pinned version)
     * must still have that timer, else nothing is applied ({@see self::TIMED_STALE}). A guard that blocks the
     * transition leaves the subject unchanged ({@see self::TIMED_BLOCKED}). A workflow without concurrency control is
     * refused before anything is read ({@see self::TIMED_UNSUPPORTED}). The workflow context carries
     * {@see self::CONTEXT_AUTOMATIC} and {@see self::CONTEXT_TIMER}.
     *
     * @throws WorkflowConflictException when a concurrent write changed the subject (nothing committed)
     *
     * @return self::TIMED_* the outcome
     *
     * @internal
     */
    public function applyTimed(object $subject, string $workflowSlug, string $transitionName): string
    {
        if ($this->concurrency->modeFor($workflowSlug) === WorkflowConcurrencyMode::None) {
            return self::TIMED_UNSUPPORTED;
        }
        $definition = $this->definitionFor($subject, $workflowSlug);
        $this->assertSubjectSupported($subject, $definition);
        $definition = $this->locator?->ensurePinned($subject, $definition) ?? $definition;
        $timed      = null;
        foreach ($definition->getTransitions() as $transition) {
            if ($transition->getName() === $transitionName && $transition->hasTimer() && WorkflowShapeValidator::timerViolation($transition) === null) {
                $timed = $transition;
            }
        }
        $workflow = $this->workflowFor($definition);
        $marked   = array_keys($workflow->getMarking($subject)->getPlaces());
        $inSource = $timed !== null ? array_intersect($timed->getFromPlaces(), $marked) : [];
        if ($timed === null || $inSource === [] || ($definition->getType() !== WorkflowType::StateMachine && count($inSource) !== count($timed->getFromPlaces()))) {
            return self::TIMED_STALE;
        }

        $outcome = self::TIMED_FIRED;
        $this->writeUnit($subject, $definition, function () use ($workflow, $subject, $transitionName, $definition, &$outcome): array {
            try {
                $workflow->apply($subject, $transitionName, [self::CONTEXT_AUTOMATIC => true, self::CONTEXT_TIMER => true]);
            } catch (NotEnabledTransitionException) {
                $outcome = self::TIMED_BLOCKED;

                return [false, []];
            }

            return [true, $this->runAutomatic($definition, $workflow, $subject)];
        });

        return $outcome === self::TIMED_BLOCKED ? self::TIMED_BLOCKED : self::TIMED_FIRED;
    }

    /**
     * The timed transitions of the version the subject runs and its marked places (since 2.5, used by the timer runner).
     *
     * @throws WorkflowNotFoundException
     *
     * @return array{0: array<string, array{from: list<string>, seconds: int, any: bool}>, 1: list<string>}
     *
     * @internal
     */
    public function timerState(object $subject, string $workflowSlug): array
    {
        $definition = $this->definitionFor($subject, $workflowSlug);
        $this->assertSubjectSupported($subject, $definition);
        $workflow = $this->workflowFor($definition);

        return [
            TimerScheduleSubscriber::timers($workflow->getMetadataStore()->getMetadata(DatabaseMetadataStore::TIMERS)),
            array_values(array_map('strval', array_keys($workflow->getMarking($subject)->getPlaces()))),
        ];
    }

    /**
     * Whether the subject can take the transition now in the workflow of the slug (guards evaluated), since 1.15.
     */
    public function can(object $subject, string $workflowSlug, string $transitionName): bool
    {
        $definition = $this->definitionFor($subject, $workflowSlug);
        $this->assertSubjectSupported($subject, $definition);

        return $this->workflowFor($definition)->can($subject, $transitionName);
    }

    /**
     * The subject's marking in the workflow of the slug, with the definition version that runs (since 1.15).
     */
    public function markingView(object $subject, string $workflowSlug): WorkflowMarkingView
    {
        $definition = $this->definitionFor($subject, $workflowSlug);
        $this->assertSubjectSupported($subject, $definition);

        return new WorkflowMarkingView(
            $definition->getSlug(),
            $definition->getVersion(),
            $definition->getTenantKey() === '' ? null : $definition->getTenantKey(),
            array_values(array_map('strval', array_keys($this->workflowFor($definition)->getMarking($subject)->getPlaces()))),
        );
    }

    /**
     * Pins the subject to the version it would start with, without applying any transition (since 1.16, see
     * {@see WorkflowRuntimeInterface::pin()}). Nothing is flushed and no workflow
     * event is dispatched: the marking is read straight from the subject's marking property.
     *
     * @throws WorkflowNotFoundException
     * @throws InvalidArgumentException
     * @throws LogicException when tenancy is off
     */
    public function pin(object $subject, string $workflowSlug, WorkflowPinMode $mode = WorkflowPinMode::KeepExisting): WorkflowPinResult
    {
        if (!$this->locator instanceof WorkflowDefinitionLocator) {
            throw new LogicException('Pinning a subject needs tenancy (nowo_workflow.tenancy.tenant_resolver).');
        }

        return $this->locator->pinSubject(
            $subject,
            $workflowSlug,
            $mode,
            fn (WorkflowDefinition $definition) => $this->assertSubjectSupported($subject, $definition),
            static fn (WorkflowDefinition $definition): array => array_values(array_map('strval', array_keys(
                (new MethodMarkingStore($definition->getType() === WorkflowType::StateMachine, $definition->getMarkingProperty()))->getMarking($subject)->getPlaces(),
            ))),
        );
    }

    /**
     * Applies a transition with the workflow resolved from the context and, when runtime.flush_after_apply is true, flushes.
     *
     * @throws WorkflowNotFoundException
     * @throws WorkflowTransitionBlockedException when the marking or a guard listener blocks the transition
     * @throws InvalidArgumentException when the subject is not supported or the transition is not defined
     */
    public function applyByContext(object $subject, WorkflowContext $context, string $transitionName): void
    {
        $context = $context->withSubjectClass($subject::class);
        $this->applyWithDefinition($subject, $this->resolveDefinitionForContext($subject, $context), $transitionName);
    }

    /**
     * Applies a transition with the workflow resolved from the subject and, when runtime.flush_after_apply is true, flushes.
     *
     * @throws WorkflowNotFoundException
     * @throws WorkflowTransitionBlockedException when the marking or a guard listener blocks the transition
     * @throws InvalidArgumentException when the subject is not supported or the transition is not defined
     */
    public function applyForSubject(object $subject, string $transitionName): void
    {
        $this->applyWithDefinition($subject, $this->resolveDefinitionForSubject($subject), $transitionName);
    }

    /**
     * Returns the transition names the subject can take in the workflow of the given slug.
     *
     * @return list<string>
     */
    public function getEnabledTransitions(object $subject, string $workflowSlug): array
    {
        return $this->getEnabledTransitionsForDefinition($subject, $this->definitionFor($subject, $workflowSlug));
    }

    /**
     * Returns the transition names the subject can take in the workflow resolved from the context.
     *
     * @return list<string>
     */
    public function getEnabledTransitionsByContext(object $subject, WorkflowContext $context): array
    {
        $context = $context->withSubjectClass($subject::class);

        return $this->getEnabledTransitionsForDefinition($subject, $this->resolveDefinitionForContext($subject, $context));
    }

    /**
     * Returns the transition names the subject can take in the workflow resolved from the subject.
     *
     * @return list<string>
     */
    public function getEnabledTransitionsForSubject(object $subject): array
    {
        return $this->getEnabledTransitionsForDefinition($subject, $this->resolveDefinitionForSubject($subject));
    }

    /**
     * Returns the current marking of the subject in the workflow of the given slug.
     */
    public function getMarking(object $subject, string $workflowSlug): string
    {
        return $this->getMarkingForDefinition($subject, $this->definitionFor($subject, $workflowSlug));
    }

    /**
     * Returns the current marking of the subject in the workflow resolved from the subject.
     */
    public function getMarkingForSubject(object $subject): string
    {
        return $this->getMarkingForDefinition($subject, $this->resolveDefinitionForSubject($subject));
    }

    /**
     * Returns the definition that applies to the subject (with tenancy: its pinned version, else its tenant's, else
     * the global template).
     */
    public function resolveForSubject(object $subject): WorkflowDefinition
    {
        return $this->resolveDefinitionForSubject($subject);
    }

    /**
     * @return list<string> automatic transitions applied after it
     */
    private function applyWithDefinition(object $subject, WorkflowDefinition $definition, string $transitionName): array
    {
        $this->assertSubjectSupported($subject, $definition);
        // Pinned before the transition (audit NO M3): concurrent first applies agree on one version.
        $definition = $this->locator?->ensurePinned($subject, $definition) ?? $definition;
        $workflow   = $this->workflowFor($definition);

        return $this->writeUnit($subject, $definition, function () use ($workflow, $subject, $transitionName, $definition): array {
            // No can() pre-check: apply() evaluates the guards itself, so each guard listener runs once per apply.
            try {
                $workflow->apply($subject, $transitionName);
            } catch (NotEnabledTransitionException $exception) {
                throw WorkflowTransitionBlockedException::fromNotEnabled($definition->getSlug(), $exception);
            } catch (UndefinedTransitionException $exception) {
                throw new InvalidArgumentException(sprintf('Transition "%s" is not defined on workflow "%s".', $transitionName, $definition->getSlug()), 0, $exception);
            }

            // The transition itself changed the marking: always flushed, with the automatic ones that followed.
            return [true, $this->runAutomatic($definition, $workflow, $subject)];
        });
    }

    /**
     * Runs a marking change of the subject under the workflow's concurrency control (REQ-RUNTIME-003) and flushes it
     * when runtime.flush_after_apply is on (only when something changed).
     *
     * - `none`, or a subject that is not a persisted entity: the change, then the flush (the 1.19 behaviour).
     * - The application owns the unit (flush_after_apply off, or the subject belongs to another manager than the one
     *   flushed here): the marking is checked first, with a row lock when a transaction is open on its connection
     *   (held until the application commits), else without one; nothing is flushed here.
     * - Otherwise one transaction on the subject's connection: check (row lock in `lock` mode), change, flush, commit.
     *
     * @param callable(): array{0: bool, 1: list<string>} $change whether the marking changed, and the automatic
     *                                                            transitions applied
     *
     * @throws WorkflowConflictException
     *
     * @return list<string> automatic transitions applied
     */
    private function writeUnit(object $subject, WorkflowDefinition $definition, callable $change): array
    {
        $mode    = $this->concurrency->modeFor($definition->getSlug());
        $manager = $mode === WorkflowConcurrencyMode::None ? null : $this->markingGuard->managerOf($subject);
        if (!$manager instanceof EntityManagerInterface) {
            return $this->flushChanged($change());
        }

        $lock = $mode === WorkflowConcurrencyMode::Lock;
        if (!$lock && !$this->markingGuard->isVersioned($manager, $subject)) {
            throw new LogicException(sprintf('Workflow "%s" uses the optimistic concurrency mode, but "%s" has no Doctrine #[Version] field: add one, or use the lock mode.', $definition->getSlug(), $subject::class));
        }
        $retryAfter = $this->concurrency->retryAfterSeconds;

        if (!$this->flushAfterApply || $manager !== $this->entityManager) {
            $connection = $manager->getConnection();
            try {
                if ($connection->isTransactionActive()) {
                    // Inside the application's transaction: in a savepoint of its own, so a failed locking read (a
                    // lock wait timeout) rolls back to it and never aborts the application's transaction (PostgreSQL
                    // 25P02). The row lock outlives the released savepoint until the application commits.
                    DoctrineTransactionRunner::forConnection($connection, $retryAfter)->run(fn (): bool => $this->markingGuard->assertUnchanged($manager, $subject, $definition, $lock, $retryAfter));
                } else {
                    $this->markingGuard->assertUnchanged($manager, $subject, $definition, false, $retryAfter);
                }
            } catch (Throwable $exception) {
                throw $this->conflictOf($exception, $definition) ?? $exception;
            }

            return $this->flushChanged($change());
        }

        try {
            $result = DoctrineTransactionRunner::forConnection($manager->getConnection(), $retryAfter)->run(function () use ($manager, $subject, $definition, $lock, $retryAfter, $change): array {
                $this->markingGuard->assertUnchanged($manager, $subject, $definition, $lock, $retryAfter);
                $result = $change();
                if ($result[0]) {
                    $manager->flush();
                }

                return $result;
            });
        } catch (Throwable $exception) {
            ClosedEntityManagerResetter::resetIfClosed($this->managerRegistry, $this->entityManager);

            throw $this->conflictOf($exception, $definition) ?? $exception;
        }
        // Committed: the audit events it persisted can go out now.
        $this->audit?->dispatchPending();

        return $result[1];
    }

    /**
     * @param array{0: bool, 1: list<string>} $result
     *
     * @return list<string>
     */
    private function flushChanged(array $result): array
    {
        if ($result[0]) {
            $this->flushIfConfigured();
        }

        return $result[1];
    }

    /**
     * The typed conflict of a lost race: the guard's own refusal, a versioned UPDATE that found a newer version, or a
     * deadlock / lock wait timeout / serialization failure; null for anything else.
     */
    private function conflictOf(Throwable $failure, WorkflowDefinition $definition): ?WorkflowConflictException
    {
        $retryAfter = $this->concurrency->retryAfterSeconds;
        for ($current = $failure; $current instanceof Throwable; $current = $current->getPrevious()) {
            if ($current instanceof WorkflowConflictException) {
                return $current;
            }
            if ($current instanceof OptimisticLockException) {
                return WorkflowConflictException::versionChanged($definition->getSlug(), $failure, $retryAfter);
            }
            if ($current instanceof TransientStorageFailure) {
                return WorkflowConflictException::lockConflict($definition->getSlug(), $failure, $current->retryAfterSeconds() ?? $retryAfter);
            }
        }

        // A deadlock, lock wait timeout or serialization failure (MySQL 1213 / 1205, MariaDB 1020, PostgreSQL
        // 40001 / 40P01 / 55P03) of a read or write outside the bundle's runner.
        return (new TransientFailureClassifier())->isTransient($failure) ? WorkflowConflictException::lockConflict($definition->getSlug(), $failure, $retryAfter) : null;
    }

    private function flushIfConfigured(): void
    {
        if (!$this->flushAfterApply) {
            return;
        }

        try {
            $this->entityManager->flush();
        } catch (Throwable $exception) {
            ClosedEntityManagerResetter::resetIfClosed($this->managerRegistry, $this->entityManager);

            throw $exception;
        }
        // The flush committed: the audit events it persisted can go out now.
        $this->audit?->dispatchPending();
    }

    private function hasAutomatic(WorkflowDefinition $definition): bool
    {
        foreach ($definition->getTransitions() as $transition) {
            if ($transition->isAutomatic()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Applies enabled automatic transitions until none is left, a marking repeats or the step limit is reached.
     *
     * @return list<string>
     */
    private function runAutomatic(WorkflowDefinition $definition, WorkflowInterface $workflow, object $subject): array
    {
        $automatic = [];
        foreach ($definition->getTransitions() as $transition) {
            if ($transition->isAutomatic()) {
                $automatic[] = $transition->getName();
            }
        }
        // No automatic transition (every 1.14 definition): no extra guard evaluation at all.
        if ($automatic === []) {
            return [];
        }
        sort($automatic);

        $applied = [];
        $seen    = [$this->markingKey($workflow, $subject) => true];
        for ($step = 0; $step < $this->maxAutomaticTransitions; ++$step) {
            $next = null;
            foreach ($automatic as $name) {
                if ($workflow->can($subject, $name)) {
                    $next = $name;

                    break;
                }
            }
            if ($next === null) {
                return $applied;
            }

            try {
                $workflow->apply($subject, $next, [self::CONTEXT_AUTOMATIC => true]);
            } catch (NotEnabledTransitionException) {
                // A guard changed its mind between the two checks: stop, nothing applied.
                return $applied;
            }
            $applied[] = $next;

            $key = $this->markingKey($workflow, $subject);
            if (isset($seen[$key])) {
                $this->logger?->warning('Workflow "{workflow}": automatic transitions loop back to a marking already reached; stopped.', ['bundle' => 'NowoWorkflowBundle', 'workflow' => $workflow->getName(), 'transitions' => $applied]);

                return $applied;
            }
            $seen[$key] = true;
        }

        if ($this->maxAutomaticTransitions > 0) {
            $this->logger?->warning('Workflow "{workflow}": stopped after {count} automatic transitions (guards.max_automatic_transitions).', ['bundle' => 'NowoWorkflowBundle', 'workflow' => $workflow->getName(), 'count' => $this->maxAutomaticTransitions]);
        }

        return $applied;
    }

    private function markingKey(WorkflowInterface $workflow, object $subject): string
    {
        $places = array_keys($workflow->getMarking($subject)->getPlaces());
        sort($places);

        return implode("\0", $places);
    }

    private function workflowFor(WorkflowDefinition $definition): WorkflowInterface
    {
        if ($this->locator?->tenancyEnabled() === true && $this->databaseRegistry instanceof DatabaseWorkflowRegistry) {
            return $this->databaseRegistry->forDefinition($definition);
        }

        return $this->registry->get($definition->getSlug());
    }

    private function definitionFor(object $subject, string $workflowSlug): WorkflowDefinition
    {
        return $this->locator instanceof WorkflowDefinitionLocator ? $this->locator->forSubject($subject, $workflowSlug) : $this->requireDefinition($workflowSlug);
    }

    private function resolveDefinitionForSubject(object $subject): WorkflowDefinition
    {
        return $this->locator instanceof WorkflowDefinitionLocator ? $this->locator->resolveForSubject($subject) : $this->resolver->resolveForSubject($subject);
    }

    private function resolveDefinitionForContext(object $subject, WorkflowContext $context): WorkflowDefinition
    {
        return $this->locator instanceof WorkflowDefinitionLocator ? $this->locator->resolveForContext($subject, $context) : $this->resolver->resolve($context);
    }

    /** @return list<string> */
    private function getEnabledTransitionsForDefinition(object $subject, WorkflowDefinition $definition): array
    {
        $this->assertSubjectSupported($subject, $definition);
        $workflow = $this->workflowFor($definition);

        return array_values(array_map(
            static fn (Transition $transition): string => $transition->getName(),
            $workflow->getEnabledTransitions($subject),
        ));
    }

    private function getMarkingForDefinition(object $subject, WorkflowDefinition $definition): string
    {
        $this->assertSubjectSupported($subject, $definition);
        $workflow = $this->workflowFor($definition);
        // A built workflow never answers an empty marking (it sets the initial place); '' only if a listener emptied it.
        $places = array_keys($workflow->getMarking($subject)->getPlaces());

        return (string) ($places[0] ?? '');
    }

    private function requireDefinition(string $workflowSlug): WorkflowDefinition
    {
        $definition = $this->definitionRepository->findOneBySlug($workflowSlug);

        if (!$definition instanceof WorkflowDefinition || !$definition->isEnabled()) {
            throw WorkflowNotFoundException::forSlug($workflowSlug);
        }

        return $definition;
    }

    private function assertSubjectSupported(object $subject, WorkflowDefinition $definition): void
    {
        if (!is_a($subject, $definition->getSubjectClass())) {
            throw new InvalidArgumentException(sprintf('Subject of type "%s" is not supported by workflow "%s" (expects "%s").', $subject::class, $definition->getSlug(), $definition->getSubjectClass()));
        }
    }
}
