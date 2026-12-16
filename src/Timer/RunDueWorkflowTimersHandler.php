<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Timer;

use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Nowo\WorkflowBundle\Model\WorkflowTimerRunResult;

/**
 * Handles {@see RunDueWorkflowTimers} (since 2.5; tagged `messenger.message_handler`, used only when Messenger is
 * installed). Safe on several consumers at once: each due timer is leased to one of them.
 *
 * @internal
 */
final readonly class RunDueWorkflowTimersHandler
{
    public function __construct(
        private WorkflowTimersInterface $timers,
    ) {
    }

    public function __invoke(RunDueWorkflowTimers $message): WorkflowTimerRunResult
    {
        return $this->timers->runDue($message->limit);
    }
}
