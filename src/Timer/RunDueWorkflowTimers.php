<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Timer;

/**
 * Messenger message (since 2.5): fire the due timed transitions, e.g. from a Symfony Scheduler recurring message
 * (`RecurringMessage::every('5 minutes', new RunDueWorkflowTimers())`). Handled by {@see RunDueWorkflowTimersHandler}.
 */
final readonly class RunDueWorkflowTimers
{
    /**
     * @param int|null $limit most timers handled (at most `timers.batch_size`; null = the batch size)
     */
    public function __construct(
        public ?int $limit = null,
    ) {
    }
}
