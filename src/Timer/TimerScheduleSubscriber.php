<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Timer;

use DateTimeImmutable;
use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;
use Nowo\WorkflowBundle\Model\WorkflowTenant;
use Nowo\WorkflowBundle\Service\DatabaseMetadataStore;
use Nowo\WorkflowBundle\Tenancy\TenancyContext;
use Nowo\WorkflowBundle\Util\SubjectClass;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Workflow\Event\EnteredEvent;
use Symfony\Component\Workflow\Transition;

use function array_intersect;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;

/**
 * Starts and stops the timers of a subject whenever a database workflow changes its marking (since 2.5,
 * `workflow.entered`, the initial marking included).
 *
 * For every timed transition of the version that runs (`nowo_timers` workflow metadata): when the subject has just
 * entered one of its source places (and is now in all of them, or in one for a state machine), its timer starts now,
 * replacing an older one (the time it entered the state is stored, in UTC); when the subject is no longer in its source
 * places, the timer is removed; otherwise it keeps running. The rows are written on the definitions' connection, inside
 * the transaction that changes the marking when it uses that connection.
 *
 * A subject without a reference yet (not persisted) gets no timer here: call
 * {@see WorkflowTimersInterface::schedule()} once it is stored. Stateless.
 *
 * @internal
 */
final readonly class TimerScheduleSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private WorkflowTimerStore $store,
        private TenancyContext $tenancy,
        private ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return ['workflow.entered' => ['onEntered', -512]];
    }

    public function onEntered(EnteredEvent $event): void
    {
        if ($event->getMetadata(DatabaseMetadataStore::BUNDLE_MARKER, null) !== true) {
            return;
        }
        $timers = self::timers($event->getMetadata(DatabaseMetadataStore::TIMERS, null));
        if ($timers === []) {
            return;
        }

        $subject   = $event->getSubject();
        $slug      = $event->getWorkflowName();
        $reference = $this->tenancy->referenceOf($subject, $slug);
        if (!$reference instanceof WorkflowSubjectRef) {
            $this->logger?->info('Workflow "{workflow}": the subject has no reference yet, its timers start when WorkflowTimersInterface::schedule() is called.', ['bundle' => 'NowoWorkflowBundle', 'workflow' => $slug]);

            return;
        }
        $transition = $event->getTransition();
        $entered    = $transition instanceof Transition ? $transition->getTos() : array_keys($event->getMarking()->getPlaces());

        $this->apply(
            $timers,
            array_map('strval', array_keys($event->getMarking()->getPlaces())),
            array_values(array_map('strval', $entered)),
            WorkflowTenant::storageKey($this->tenancy->tenantOf($subject, $slug)),
            $slug,
            SubjectClass::real($subject),
            $reference->id,
            $this->clock?->now() ?? new DateTimeImmutable(),
            false,
        );
    }

    /**
     * Brings the stored timers of a subject in line with its marking.
     *
     * @param array<string, array{from: list<string>, seconds: int, any: bool}> $timers
     * @param list<string> $marking places marked now
     * @param list<string> $entered places entered now (their timers restart)
     * @param bool $keepRunning true (schedule()): a timer that runs already is kept, a missing one starts now
     *
     * @return int timers running afterwards
     */
    public function apply(array $timers, array $marking, array $entered, string $tenantKey, string $slug, string $subjectClass, string $reference, DateTimeImmutable $now, bool $keepRunning): int
    {
        $now     = WorkflowTimerStore::utc($now);
        $stored  = [];
        $running = 0;
        foreach ($this->store->forSubject($tenantKey, $slug, $reference) as $row) {
            $stored[$row->transition] = true;
        }
        foreach ($timers as $name => $timer) {
            $marked = array_intersect($timer['from'], $marking);
            $active = $timer['any'] ? $marked !== [] : count($marked) === count($timer['from']);
            if (!$active) {
                if (isset($stored[$name])) {
                    // @igor-ignore - A database delete through a stateless DBAL store, not a change of the service.
                    $this->store->remove($tenantKey, $slug, $reference, $name);
                }

                continue;
            }
            ++$running;
            $restart = array_intersect($timer['from'], $entered) !== [];
            if (($restart && !$keepRunning) || !isset($stored[$name])) {
                $this->store->put($tenantKey, $slug, $subjectClass, $reference, $name, $now, $now->modify('+' . $timer['seconds'] . ' seconds'));
            }
        }

        return $running;
    }

    /**
     * The timers of the workflow metadata, shape-checked.
     *
     * @return array<string, array{from: list<string>, seconds: int, any: bool}>
     */
    public static function timers(mixed $metadata): array
    {
        $timers = [];
        foreach (is_array($metadata) ? $metadata : [] as $name => $timer) {
            if (!is_string($name) || !is_array($timer) || !is_array($timer['from'] ?? null) || !is_int($timer['seconds'] ?? null) || !is_bool($timer['any'] ?? null)) {
                continue;
            }
            $from = [];
            foreach ($timer['from'] as $place) {
                if (is_string($place) && !in_array($place, $from, true)) {
                    $from[] = $place;
                }
            }
            $timers[$name] = ['from' => $from, 'seconds' => $timer['seconds'], 'any' => $timer['any']];
        }

        return $timers;
    }
}
