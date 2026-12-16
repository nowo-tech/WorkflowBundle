<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Support\Tenancy;

use Doctrine\Persistence\ManagerRegistry;
use Nowo\WorkflowBundle\Contract\WorkflowSubjectLoaderInterface;
use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;
use Nowo\WorkflowBundle\Tests\Integration\Tenancy\Domain\TenantSubject;

/**
 * The host's subject loader of the timer tests (since 2.5): a subject by its UUID, from its own manager.
 */
final readonly class HostSubjectLoader implements WorkflowSubjectLoaderInterface
{
    public function __construct(private ManagerRegistry $doctrine)
    {
    }

    public function load(string $subjectClass, WorkflowSubjectRef $reference): ?object
    {
        $subject = $this->doctrine->getManagerForClass($subjectClass)?->getRepository($subjectClass)->findOneBy(['uuid' => $reference->id]);

        return $subject instanceof TenantSubject ? $subject : null;
    }
}
