<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Support\Tenancy;

use Doctrine\Persistence\ManagerRegistry;
use Nowo\WorkflowBundle\Contract\WorkflowSubjectLoaderInterface;
use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;
use Nowo\WorkflowBundle\Model\WorkflowTenant;
use Nowo\WorkflowBundle\Tests\Integration\Tenancy\Domain\TenantSubject;

/**
 * The host's subject loader of the timer tests (since 2.5): a subject by its UUID, from its own manager.
 */
final readonly class HostSubjectLoader implements WorkflowSubjectLoaderInterface
{
    public function __construct(private ManagerRegistry $doctrine)
    {
    }

    public function load(string $subjectClass, WorkflowSubjectRef $reference, ?WorkflowTenant $tenant): ?object
    {
        $subject = $this->doctrine->getManagerForClass($subjectClass)?->getRepository($subjectClass)->findOneBy(['uuid' => $reference->id]); // by UUID only: the runner checks the tenant

        return $subject instanceof TenantSubject ? $subject : null;
    }
}
