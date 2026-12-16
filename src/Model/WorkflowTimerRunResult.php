<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Model;

use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Nowo\WorkflowBundle\Event\WorkflowTimerSkippedEvent;

use function array_sum;

/**
 * What one {@see WorkflowTimersInterface::runDue()} call did (since 2.5).
 */
final readonly class WorkflowTimerRunResult
{
    /**
     * @param int $fired timed transitions applied
     * @param array<string, int> $skipped timers dropped without firing, by reason ({@see WorkflowTimerSkippedEvent})
     * @param int $conflicts timers given back after a concurrent change of the subject (retried after `timers.retry_after`)
     * @param int $failed timers given back after an error (logged; retried after `timers.retry_after`)
     * @param int $contended due timers another runner leased first
     */
    public function __construct(
        public int $fired = 0,
        public array $skipped = [],
        public int $conflicts = 0,
        public int $failed = 0,
        public int $contended = 0,
    ) {
    }

    /**
     * Timers dropped without firing, all reasons.
     */
    public function skippedTotal(): int
    {
        return array_sum($this->skipped);
    }
}
