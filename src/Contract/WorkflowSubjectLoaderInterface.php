<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Contract;

use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;

/**
 * Host port (since 2.5, `nowo_workflow.timers.subject_loader`): the subject of a reference, so the timer runner can
 * apply a timed transition to it. The inverse of {@see WorkflowSubjectReferenceResolverInterface}.
 *
 * Return the managed entity (the runner refreshes it, applies the transition and flushes its entity manager in one
 * transaction), or null when the subject no longer exists (its timer is then dropped). Never return an object of
 * another tenant than the reference's: the reference is the host's own id.
 */
interface WorkflowSubjectLoaderInterface
{
    /**
     * @param class-string $subjectClass the subject class the timer was started for
     */
    public function load(string $subjectClass, WorkflowSubjectRef $reference): ?object;
}
