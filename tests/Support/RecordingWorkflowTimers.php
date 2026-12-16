<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Support;

use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Nowo\WorkflowBundle\Model\WorkflowTimerRunResult;

/**
 * A WorkflowTimersInterface that records the limits it is asked for and answers a fixed result (since 2.5).
 */
final class RecordingWorkflowTimers implements WorkflowTimersInterface
{
    /** @var list<int|null> */
    public array $limits = [];

    public function __construct(private readonly WorkflowTimerRunResult $result = new WorkflowTimerRunResult())
    {
    }

    public function runDue(?int $limit = null): WorkflowTimerRunResult
    {
        $this->limits[] = $limit;

        return $this->result;
    }

    public function schedule(object $subject, string $workflowSlug): int
    {
        return 0;
    }

    public function pending(object $subject, string $workflowSlug): array
    {
        return [];
    }
}
