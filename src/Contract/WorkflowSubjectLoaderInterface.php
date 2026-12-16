<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Contract;

use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;
use Nowo\WorkflowBundle\Model\WorkflowTenant;

/**
 * Host port (since 2.5, `nowo_workflow.timers.subject_loader`): the subject of a reference, so the timer runner can
 * apply a timed transition to it. The inverse of {@see WorkflowSubjectReferenceResolverInterface}.
 *
 * Return the managed entity (the runner refreshes it, applies the transition and flushes its entity manager in one
 * transaction), or null when the subject no longer exists (its timer is then dropped). Look the subject up within the
 * given tenant: the runner checks that the tenant and the reference of what it gets back match the timer, and drops
 * the timer otherwise (reason `subject_mismatch`).
 */
interface WorkflowSubjectLoaderInterface
{
    /**
     * @param class-string $subjectClass the subject class the timer was started for
     * @param WorkflowTenant|null $tenant the tenant the timer was started in (null: a subject without a tenant)
     */
    public function load(string $subjectClass, WorkflowSubjectRef $reference, ?WorkflowTenant $tenant): ?object;
}
