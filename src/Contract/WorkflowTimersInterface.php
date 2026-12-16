<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Contract;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Exception\WorkflowNotFoundException;
use Nowo\WorkflowBundle\Model\WorkflowTimerRunResult;
use Nowo\WorkflowBundle\Model\WorkflowTimerView;
use Nowo\WorkflowBundle\Timer\RunDueWorkflowTimers;

/**
 * Port of the timed transitions (since 2.5, `nowo_workflow.timers.enabled`): a transition with a timer is applied
 * automatically, by a system actor, once the subject has been in its source place for its delay (hours or days,
 * counted in UTC from the moment the subject entered the place).
 *
 * The bundle starts and stops timers itself whenever a database workflow changes a subject's marking. Something must
 * then call {@see runDue()} regularly: the `nowo:workflow:timers:run` command (cron, Symfony Scheduler) or the
 * {@see RunDueWorkflowTimers} Messenger message. Running it on several workers or replicas
 * at once is safe: each due timer is leased to one runner and fires once.
 */
interface WorkflowTimersInterface
{
    /**
     * Fires the due timers, the most overdue first, at most $limit (default and maximum: `timers.batch_size`).
     */
    public function runDue(?int $limit = null): WorkflowTimerRunResult;

    /**
     * Starts the timers of the subject's current marking that are not running yet (they count from now), and removes
     * those of places it is no longer in. For a subject whose marking was set without the workflow (a new subject
     * stored with its initial place, an import), or that had no reference when its marking changed.
     *
     * @throws WorkflowNotFoundException
     * @throws InvalidArgumentException when the subject has no reference yet (store it first)
     *
     * @return int timers running for the subject afterwards
     */
    public function schedule(object $subject, string $workflowSlug): int;

    /**
     * The subject's running timers in the workflow, soonest first.
     *
     * @return list<WorkflowTimerView>
     */
    public function pending(object $subject, string $workflowSlug): array;
}
