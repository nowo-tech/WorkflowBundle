<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A pending timed transition of a subject (since 2.5): the subject entered the transition's source place at
 * `entered_at` (UTC); the timer runner applies the transition once `due_at` (UTC) has passed.
 *
 * One row per tenant, workflow, subject and transition, written and read by the bundle with plain DBAL statements
 * (never through an application's unit of work). `lease_owner` / `lease_until` mark the row a runner is firing, so
 * several workers or replicas never fire it twice. The subject's marking stays the truth: a runner re-checks it before
 * firing. No personal data: the subject reference is the host's id of a business object.
 */
#[ORM\Entity]
#[ORM\Table(name: 'workflow_timer')]
#[ORM\UniqueConstraint(name: 'uniq_workflow_timer', columns: ['tenant_key', 'workflow_slug', 'subject_ref', 'transition_name'])]
#[ORM\Index(name: 'idx_workflow_timer_due', columns: ['due_at'])]
class WorkflowTimer
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    protected ?int $id = null;

    /** Written by WorkflowTimerStore (DBAL) only; mapped so the schema tools create the column. */
    #[ORM\Column(name: 'lease_owner', type: Types::STRING, length: 64, nullable: true)]
    private ?string $leaseOwner = null; // @phpstan-ignore property.unusedType

    /** Written by WorkflowTimerStore (DBAL) only. */
    #[ORM\Column(name: 'lease_until', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $leaseUntil = null; // @phpstan-ignore property.unusedType

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $attempts = 0;

    /**
     * Creates the timer of a subject.
     */
    public function __construct(
        #[ORM\Column(name: 'tenant_key', type: Types::STRING, length: 128)]
        private string $tenantKey,
        #[ORM\Column(name: 'workflow_slug', type: Types::STRING, length: 128)]
        private string $workflowSlug,
        #[ORM\Column(name: 'subject_class', type: Types::STRING, length: 255)]
        private string $subjectClass,
        #[ORM\Column(name: 'subject_ref', type: Types::STRING, length: 128)]
        private string $subjectRef,
        #[ORM\Column(name: 'transition_name', type: Types::STRING, length: 128)]
        private string $transitionName,
        #[ORM\Column(name: 'entered_at', type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $enteredAt,
        #[ORM\Column(name: 'due_at', type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $dueAt,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenantKey(): string
    {
        return $this->tenantKey;
    }

    public function getWorkflowSlug(): string
    {
        return $this->workflowSlug;
    }

    public function getSubjectClass(): string
    {
        return $this->subjectClass;
    }

    public function getSubjectRef(): string
    {
        return $this->subjectRef;
    }

    public function getTransitionName(): string
    {
        return $this->transitionName;
    }

    public function getEnteredAt(): DateTimeImmutable
    {
        return $this->enteredAt;
    }

    public function getDueAt(): DateTimeImmutable
    {
        return $this->dueAt;
    }

    public function getLeaseOwner(): ?string
    {
        return $this->leaseOwner;
    }

    public function getLeaseUntil(): ?DateTimeImmutable
    {
        return $this->leaseUntil;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }
}
