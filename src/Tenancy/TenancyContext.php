<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tenancy;

use Nowo\WorkflowBundle\Contract\WorkflowActorProviderInterface;
use Nowo\WorkflowBundle\Contract\WorkflowSubjectReferenceResolverInterface;
use Nowo\WorkflowBundle\Contract\WorkflowSystemActorInterface;
use Nowo\WorkflowBundle\Contract\WorkflowTenantResolverInterface;
use Nowo\WorkflowBundle\Model\WorkflowActorRef;
use Nowo\WorkflowBundle\Model\WorkflowSubject;
use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;
use Nowo\WorkflowBundle\Model\WorkflowTenant;

/**
 * The host's runtime tenancy ports in one place (since 1.15). Stateless: every answer is asked to the host per call
 * (FrankenPHP worker mode, kernel reset false: nothing about a subject, tenant or actor is kept).
 *
 * Tenancy is on only when a tenant resolver is configured; without it every method answers as 1.14 did (no tenant).
 *
 * @internal
 */
final readonly class TenancyContext
{
    public function __construct(
        private ?WorkflowTenantResolverInterface $tenantResolver = null,
        private ?WorkflowSubjectReferenceResolverInterface $referenceResolver = null,
        private ?WorkflowActorProviderInterface $actorProvider = null,
        private ?WorkflowSystemActorInterface $systemActor = null,
    ) {
    }

    public function enabled(): bool
    {
        return $this->tenantResolver instanceof WorkflowTenantResolverInterface;
    }

    /**
     * The subject's tenant (null without tenancy or for a subject without a tenant).
     */
    public function tenantOf(object $subject, string $workflowSlug = ''): ?WorkflowTenant
    {
        return $this->tenantResolver?->tenantOf(new WorkflowSubject($subject, $workflowSlug));
    }

    public function referenceOf(object $subject, string $workflowSlug = ''): ?WorkflowSubjectRef
    {
        return $this->referenceResolver?->referenceOf(new WorkflowSubject($subject, $workflowSlug));
    }

    /**
     * The actor applying transitions now: since 2.5 the system actor of a running {@see WorkflowSystemActorInterface}
     * operation, else the actor provider's (a provider can never return a system actor: its flag is cleared).
     */
    public function currentActor(): ?WorkflowActorRef
    {
        $system = $this->systemActor?->current();
        if ($system instanceof WorkflowActorRef) {
            return $system;
        }
        $actor = $this->actorProvider?->currentActor();

        return $actor instanceof WorkflowActorRef && $actor->system ? new WorkflowActorRef($actor->id) : $actor;
    }
}
