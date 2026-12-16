<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A place (state) within a persisted workflow definition.
 */
#[ORM\Entity]
#[ORM\Table(name: 'workflow_place')]
#[ORM\UniqueConstraint(name: 'uniq_workflow_place_name', columns: ['workflow_id', 'name'])]
class WorkflowPlace
{
    use LabelTranslationTrait;
    // Since 2.5: typed metadata (nowo_workflow.metadata.places).
    use MetadataValuesTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: WorkflowDefinition::class, inversedBy: 'places')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?WorkflowDefinition $workflow = null;

    #[ORM\Column(type: Types::STRING, length: 128)]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $label;

    #[ORM\Column(name: 'sort_order', type: Types::INTEGER)]
    private int $sortOrder;

    /**
     * Creates a place with its name, optional label and sort order.
     */
    public function __construct(string $name, ?string $label = null, int $sortOrder = 0)
    {
        $this->name      = $name;
        $this->label     = $label;
        $this->sortOrder = $sortOrder;
    }

    /**
     * Returns the database identifier (null before the first flush).
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the owning workflow definition.
     */
    public function getWorkflow(): ?WorkflowDefinition
    {
        return $this->workflow;
    }

    /**
     * Sets the owning workflow definition.
     */
    public function setWorkflow(?WorkflowDefinition $workflow): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->workflow = $workflow;

        return $this;
    }

    /**
     * Returns the technical place name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Sets the technical place name.
     */
    public function setName(string $name): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->name = $name;

        return $this;
    }

    /**
     * Returns the optional display label.
     */
    public function getLabel(): ?string
    {
        return $this->label;
    }

    /**
     * Sets the optional display label.
     */
    public function setLabel(?string $label): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->label = $label;

        return $this;
    }

    /**
     * Returns the display order of the place.
     */
    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    /**
     * Sets the display order of the place.
     */
    public function setSortOrder(int $sortOrder): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->sortOrder = $sortOrder;

        return $this;
    }

    /**
     * Returns the label, or the name when no label is set.
     */
    public function getDisplayLabel(): string
    {
        return $this->label ?? $this->name;
    }
}
