<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Timer;

use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Nowo\WorkflowBundle\Model\WorkflowTimerRunResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handles {@see RunDueWorkflowTimers} (since 2.5; registered by the autoconfigured `#[AsMessageHandler]` attribute, which is inert unless Messenger
 * is installed). Safe on several consumers at once: each due timer is leased to one of them.
 *
 * Route the message to an asynchronous transport: the runner flushes and commits the subjects' entity managers, which
 * inside a request would also write the request's own pending changes. Handled while a request is on the stack (a
 * `sync://` transport), it logs a warning.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class RunDueWorkflowTimersHandler
{
    public function __construct(
        private WorkflowTimersInterface $timers,
        private ?RequestStack $requestStack = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(RunDueWorkflowTimers $message): WorkflowTimerRunResult
    {
        if ($this->requestStack?->getCurrentRequest() instanceof Request) {
            $this->logger?->warning('RunDueWorkflowTimers is handled inside a request (synchronous transport): the timer runner flushes the subjects\' entity managers, including the request\'s pending changes. Route the message to an asynchronous transport.', ['bundle' => 'NowoWorkflowBundle']);
        }

        return $this->timers->runDue($message->limit);
    }
}
