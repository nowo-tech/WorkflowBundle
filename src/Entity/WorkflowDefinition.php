<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use LogicException;
use Nowo\WorkflowBundle\Enum\WorkflowDefinitionStatus;
use Nowo\WorkflowBundle\Enum\WorkflowType;
use Nowo\WorkflowBundle\Model\WorkflowContext;
use Nowo\WorkflowBundle\Model\WorkflowTenant;
use Nowo\WorkflowBundle\Repository\WorkflowDefinitionRepository;
use Nowo\WorkflowBundle\Service\WorkflowVersioning;
use Nowo\WorkflowBundle\Util\SubjectClass;
use SortDirection;

use function array_flip;
use function array_intersect_key;
use function implode;
use function json_encode;
use function sort;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Persisted Symfony Workflow definition (places, transitions, subject binding).
 */
#[ORM\Entity(repositoryClass: WorkflowDefinitionRepository::class)]
#[ORM\Table(name: 'workflow_definition')]
#[ORM\UniqueConstraint(name: 'uniq_workflow_definition_scope', columns: ['tenant_key', 'slug', 'version'])]
class WorkflowDefinition
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    protected ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 128)]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 128)]
    private string $slug;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: WorkflowType::class)]
    private WorkflowType $type;

    #[ORM\Column(name: 'initial_place', type: Types::STRING, length: 128)]
    private string $initialPlace;

    #[ORM\Column(name: 'subject_class', type: Types::STRING, length: 255)]
    private string $subjectClass;

    #[ORM\Column(name: 'marking_property', type: Types::STRING, length: 128)]
    private string $markingProperty = 'status';

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $enabled = true;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $priority = 0;

    /**
     * No database default: MySQL rejects literal defaults on JSON columns (error 1101); the PHP default applies.
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $metadata = [];

    /** @var Collection<int, WorkflowMatchRule> */
    #[ORM\OneToMany(
        targetEntity: WorkflowMatchRule::class,
        mappedBy: 'workflow',
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    #[ORM\OrderBy(['sortOrder' => SortDirection::Ascending, 'parameterKey' => SortDirection::Ascending])]
    private Collection $matchRules;

    /** @var Collection<int, WorkflowPlace> */
    #[ORM\OneToMany(
        targetEntity: WorkflowPlace::class,
        mappedBy: 'workflow',
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    #[ORM\OrderBy(['sortOrder' => SortDirection::Ascending, 'name' => SortDirection::Ascending])]
    private Collection $places;

    /** @var Collection<int, WorkflowTransition> */
    #[ORM\OneToMany(
        targetEntity: WorkflowTransition::class,
        mappedBy: 'workflow',
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    #[ORM\OrderBy(['name' => SortDirection::Ascending])]
    private Collection $transitions;

    /** Owner tenant of this definition ('' = global template), since 1.15. */
    #[ORM\Column(name: 'tenant_key', type: Types::STRING, length: 128, options: ['default' => ''])]
    private string $tenantKey = '';

    /** Version number within (tenant, slug), since 1.15 (always 1 without tenancy). */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    /** Since 1.15: published (runs) or draft (edited, never runs). */
    #[ORM\Column(type: Types::STRING, length: 16, enumType: WorkflowDefinitionStatus::class, options: ['default' => 'published'])]
    private WorkflowDefinitionStatus $status = WorkflowDefinitionStatus::Published;

    /** Version of the global template this tenant definition was cloned from (null = not a clone), since 1.15. */
    #[ORM\Column(name: 'template_version', type: Types::INTEGER, nullable: true)]
    private ?int $templateVersion = null;

    /**
     * Since 2.5: on a global template, tenant copies of it keep its structure (places, transitions, wiring, transition
     * kinds, permission guards and locked metadata keys); tenants edit labels, conditions, timer delays and the
     * metadata keys the schema marks `editable_when_locked` only. Independent of `tenancy.lock_clone_structure`.
     */
    #[ORM\Column(name: 'structure_locked', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $structureLocked = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    /**
     * Creates a definition with its name, slug, initial place, subject class and type.
     */
    public function __construct(
        string $name,
        string $slug,
        string $initialPlace,
        string $subjectClass,
        WorkflowType $type = WorkflowType::StateMachine,
    ) {
        $this->name         = $name;
        $this->slug         = $slug;
        $this->initialPlace = $initialPlace;
        $this->subjectClass = $subjectClass;
        $this->type         = $type;
        $this->places       = new ArrayCollection();
        $this->transitions  = new ArrayCollection();
        $this->matchRules   = new ArrayCollection();
        $this->createdAt    = new DateTimeImmutable();
        $this->updatedAt    = new DateTimeImmutable();
    }

    /**
     * Returns the database identifier (null before the first flush).
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the human-readable name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Sets the human-readable name.
     */
    public function setName(string $name): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->name = $name;

        return $this->touch();
    }

    /**
     * Returns the unique slug used to look the workflow up.
     */
    public function getSlug(): string
    {
        return $this->slug;
    }

    /**
     * Sets the unique slug used to look the workflow up.
     */
    public function setSlug(string $slug): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->slug = $slug;

        return $this->touch();
    }

    /**
     * Returns the workflow type (workflow or state machine).
     */
    public function getType(): WorkflowType
    {
        return $this->type;
    }

    /**
     * Sets the workflow type (workflow or state machine).
     */
    public function setType(WorkflowType $type): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->type = $type;

        return $this->touch();
    }

    /**
     * Returns the initial place name.
     */
    public function getInitialPlace(): string
    {
        return $this->initialPlace;
    }

    /**
     * Sets the initial place name.
     */
    public function setInitialPlace(string $initialPlace): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->initialPlace = $initialPlace;

        return $this->touch();
    }

    /**
     * Returns the FQCN of the subjects this workflow applies to.
     */
    public function getSubjectClass(): string
    {
        return $this->subjectClass;
    }

    /**
     * Sets the FQCN of the subjects this workflow applies to.
     */
    public function setSubjectClass(string $subjectClass): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->subjectClass = $subjectClass;

        return $this->touch();
    }

    /**
     * Returns the subject property that stores the marking.
     */
    public function getMarkingProperty(): string
    {
        return $this->markingProperty;
    }

    /**
     * Sets the subject property that stores the marking.
     */
    public function setMarkingProperty(string $markingProperty): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->markingProperty = $markingProperty;

        return $this->touch();
    }

    /**
     * Tells whether the definition can be resolved at runtime.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Enables or disables runtime resolution of the definition.
     */
    public function setEnabled(bool $enabled): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->enabled = $enabled;

        return $this->touch();
    }

    /**
     * Returns the optional description.
     */
    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * Sets the optional description.
     */
    public function setDescription(?string $description): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->description = $description;

        return $this->touch();
    }

    /**
     * Returns the priority used to break ties between equally specific matches.
     */
    public function getPriority(): int
    {
        return $this->priority;
    }

    /**
     * Sets the priority used to break ties between equally specific matches.
     */
    public function setPriority(int $priority): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->priority = $priority;

        return $this->touch();
    }

    /**
     * Returns the free-form workflow metadata.
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * Replaces the free-form workflow metadata.
     *
     * @param array<string, mixed> $metadata
     */
    public function setMetadata(array $metadata): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->metadata = $metadata;

        return $this->touch();
    }

    /**
     * Returns the match rules (all must match the lookup context).
     *
     * @return Collection<int, WorkflowMatchRule>
     */
    public function getMatchRules(): Collection
    {
        return $this->matchRules;
    }

    /**
     * Adds a match rule and links it to this definition.
     */
    public function addMatchRule(WorkflowMatchRule $rule): self
    {
        if (!$this->matchRules->contains($rule)) {
            $this->matchRules->add($rule);
            $rule->setWorkflow($this);
        }

        return $this->touch();
    }

    /**
     * Removes a match rule and unlinks it from this definition.
     */
    public function removeMatchRule(WorkflowMatchRule $rule): self
    {
        if ($this->matchRules->removeElement($rule) && $rule->getWorkflow() === $this) {
            $rule->setWorkflow(null);
        }

        return $this->touch();
    }

    /**
     * Tells whether the definition has no match rules (default for its subject class).
     */
    public function isDefaultMatcher(): bool
    {
        return $this->matchRules->isEmpty();
    }

    /**
     * Returns the match rules as a key-sorted parameter map.
     *
     * @return array<string, string>
     */
    public function getMatchParameters(): array
    {
        $parameters = [];
        foreach ($this->matchRules as $rule) {
            $parameters[$rule->getParameterKey()] = $rule->getParameterValue();
        }

        ksort($parameters);

        return $parameters;
    }

    /**
     * Tells whether the subject class and every match rule match the given context.
     */
    public function matchesContext(WorkflowContext $context): bool
    {
        if ($context->subjectClass !== null && !SubjectClass::matches($context->subjectClass, $this->subjectClass)) {
            return false;
        }

        foreach ($this->matchRules as $rule) {
            if ($context->get($rule->getParameterKey()) !== $rule->getParameterValue()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the number of match rules (more rules = more specific).
     */
    public function getMatchSpecificity(): int
    {
        return $this->matchRules->count();
    }

    /**
     * Returns the places of the workflow.
     *
     * @return Collection<int, WorkflowPlace>
     */
    public function getPlaces(): Collection
    {
        return $this->places;
    }

    /**
     * Adds a place and links it to this definition.
     */
    public function addPlace(WorkflowPlace $place): self
    {
        if (!$this->places->contains($place)) {
            $this->places->add($place);
            $place->setWorkflow($this);
        }

        return $this->touch();
    }

    /**
     * Removes a place and unlinks it from this definition.
     */
    public function removePlace(WorkflowPlace $place): self
    {
        if ($this->places->removeElement($place) && $place->getWorkflow() === $this) {
            $place->setWorkflow(null);
        }

        return $this->touch();
    }

    /**
     * Returns the transitions of the workflow.
     *
     * @return Collection<int, WorkflowTransition>
     */
    public function getTransitions(): Collection
    {
        return $this->transitions;
    }

    /**
     * Adds a transition and links it to this definition.
     */
    public function addTransition(WorkflowTransition $transition): self
    {
        if (!$this->transitions->contains($transition)) {
            $this->transitions->add($transition);
            $transition->setWorkflow($this);
        }

        return $this->touch();
    }

    /**
     * Removes a transition and unlinks it from this definition.
     */
    public function removeTransition(WorkflowTransition $transition): self
    {
        if ($this->transitions->removeElement($transition) && $transition->getWorkflow() === $this) {
            $transition->setWorkflow(null);
        }

        return $this->touch();
    }

    /**
     * Returns the creation timestamp.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns the last modification timestamp.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Returns the place names in sort order.
     *
     * @return list<string>
     */
    public function getPlaceNames(): array
    {
        return array_values(array_map(
            static fn (WorkflowPlace $place): string => $place->getName(),
            $this->places->toArray(),
        ));
    }

    /**
     * The owner tenant (null = global template), since 1.15.
     */
    public function getTenant(): ?WorkflowTenant
    {
        return WorkflowTenant::fromStorageKey($this->tenantKey);
    }

    /**
     * The stored tenant key ('' = global template), since 1.15.
     */
    public function getTenantKey(): string
    {
        return $this->tenantKey;
    }

    /**
     * Whether this definition belongs to the tenant (null = global), compared byte for byte (since 1.15).
     */
    public function belongsTo(?WorkflowTenant $tenant): bool
    {
        return $this->tenantKey === WorkflowTenant::storageKey($tenant);
    }

    /**
     * The version number within (tenant, slug), since 1.15.
     */
    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * The lifecycle status of this version, since 1.15.
     */
    public function getStatus(): WorkflowDefinitionStatus
    {
        return $this->status;
    }

    public function isDraft(): bool
    {
        return $this->status === WorkflowDefinitionStatus::Draft;
    }

    /**
     * Whether this version is published and picked for new subjects (not a draft, not retired), since 1.16.
     */
    public function isPublished(): bool
    {
        return $this->status === WorkflowDefinitionStatus::Published;
    }

    /**
     * Whether this version belongs to a retired tenant clone (since 1.16): it still runs the subjects pinned to it, new
     * subjects run the global template.
     */
    public function isRetired(): bool
    {
        return $this->status === WorkflowDefinitionStatus::Retired;
    }

    /**
     * A tenant definition copied from a global template (since 1.16): a tenant scope and a template version.
     */
    public function isTemplateClone(): bool
    {
        return $this->tenantKey !== '' && $this->templateVersion !== null;
    }

    /**
     * Retires this published version (since 1.16, see {@see WorkflowDefinitionStatus::Retired}).
     *
     * @throws LogicException when the version is not published
     */
    public function retire(): self
    {
        if (!$this->isPublished()) {
            throw new LogicException(sprintf('Version %d of workflow "%s" is not published.', $this->version, $this->slug));
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->status = WorkflowDefinitionStatus::Retired;

        return $this->touch();
    }

    /**
     * Puts this retired version back into service (since 1.16).
     *
     * @throws LogicException when the version is not retired
     */
    public function reinstate(): self
    {
        if (!$this->isRetired()) {
            throw new LogicException(sprintf('Version %d of workflow "%s" is not retired.', $this->version, $this->slug));
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->status = WorkflowDefinitionStatus::Published;

        return $this->touch();
    }

    /**
     * The structure of the workflow (since 1.16): initial place, place names and transitions (name, from and to places),
     * in a canonical order. Labels, guards and the order of places are not part of it. Two definitions with the same
     * structure accept the same markings and moves ({@see WorkflowVersioning} compares a locked clone with its template).
     *
     * @return array{initial: string, places: list<string>, transitions: list<string>}
     */
    public function structure(): array
    {
        $places = $this->getPlaceNames();
        sort($places);
        $transitions = [];
        foreach ($this->transitions as $transition) {
            $from = $transition->getFromPlaces();
            $to   = $transition->getToPlaces();
            sort($from);
            sort($to);
            $transitions[] = $transition->getName() . ':' . implode(',', $from) . '>' . implode(',', $to);
        }
        sort($transitions);

        return ['initial' => $this->initialPlace, 'places' => $places, 'transitions' => $transitions];
    }

    /**
     * Whether tenant copies of this (global) definition keep its structure, since 2.5 (see the property).
     */
    public function isStructureLocked(): bool
    {
        return $this->structureLocked;
    }

    public function setStructureLocked(bool $structureLocked): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->structureLocked = $structureLocked;

        return $this;
    }

    /**
     * The strict structure a per-workflow structure lock keeps (since 2.5): {@see structure()} plus, per transition,
     * whether it is automatic, whether it has a timer and in which unit, and its permission guard, plus the values of
     * the metadata keys a lock freezes. Labels, conditions and timer delays are not part of it.
     *
     * @param list<string> $lockedPlaceKeys metadata keys of places a lock freezes
     * @param list<string> $lockedTransitionKeys metadata keys of transitions a lock freezes
     *
     * @return array{initial: string, places: list<string>, transitions: list<string>, kinds: list<string>, metadata: list<string>}
     */
    public function strictStructure(array $lockedPlaceKeys = [], array $lockedTransitionKeys = []): array
    {
        $kinds    = [];
        $metadata = [];
        foreach ($this->transitions as $transition) {
            $kinds[]    = $transition->getName() . ':' . ($transition->isAutomatic() ? 'automatic' : 'manual') . ':' . ($transition->hasTimer() ? 'timer-' . $transition->getTimerUnit()?->value : 'no-timer') . ':' . ($transition->getGuardPermission() ?? '');
            $metadata[] = 'transition:' . $transition->getName() . ':' . json_encode(array_intersect_key($transition->getMetadata(), array_flip($lockedTransitionKeys)), JSON_THROW_ON_ERROR);
        }
        foreach ($this->places as $place) {
            $metadata[] = 'place:' . $place->getName() . ':' . json_encode(array_intersect_key($place->getMetadata(), array_flip($lockedPlaceKeys)), JSON_THROW_ON_ERROR);
        }
        sort($kinds);
        sort($metadata);

        return $this->structure() + ['kinds' => $kinds, 'metadata' => $metadata];
    }

    /**
     * Makes a new, unsaved definition the first draft of a scope (since 1.15, tenancy).
     */
    public function startAsDraft(?WorkflowTenant $tenant): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->tenantKey = WorkflowTenant::storageKey($tenant);
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->version = 1;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->status = WorkflowDefinitionStatus::Draft;

        return $this->touch();
    }

    /**
     * Turns this draft into a published version (new subjects start with it), since 1.15.
     */
    public function publish(): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->status = WorkflowDefinitionStatus::Published;

        return $this->touch();
    }

    /**
     * The version of the global template this definition was cloned from (null = not a clone), since 1.15.
     */
    public function getTemplateVersion(): ?int
    {
        return $this->templateVersion;
    }

    /**
     * A new, unsaved draft copy of this definition (since 1.15): same name, slug, binding, places, transitions (with
     * their guards), match rules and metadata, for the given tenant and version.
     *
     * @param int|null $templateVersion version of the global template it is cloned from (null = not a clone)
     */
    public function copyAsDraft(?WorkflowTenant $tenant, int $version, ?int $templateVersion = null): self
    {
        $copy                  = new self($this->name, $this->slug, $this->initialPlace, $this->subjectClass, $this->type);
        $copy->markingProperty = $this->markingProperty;
        $copy->enabled         = $this->enabled;
        $copy->description     = $this->description;
        $copy->priority        = $this->priority;
        $copy->metadata        = $this->metadata;
        $copy->tenantKey       = WorkflowTenant::storageKey($tenant);
        $copy->version         = $version;
        $copy->status          = WorkflowDefinitionStatus::Draft;
        $copy->templateVersion = $templateVersion ?? ($this->tenantKey === $copy->tenantKey ? $this->templateVersion : null);
        // Since 2.5: the flag is copied (a tenant copy never uses its own flag: the lock follows its template).
        $copy->structureLocked = $this->structureLocked;
        foreach ($this->places as $place) {
            $copy->addPlace((new WorkflowPlace($place->getName(), $place->getLabel(), $place->getSortOrder()))
                ->setLabelTranslation($place->getLabelKey(), $place->getLabelDomain())
                ->setMetadata($place->getMetadata()));
        }
        foreach ($this->transitions as $transition) {
            $copy->addTransition((new WorkflowTransition($transition->getName(), $transition->getFromPlaces(), $transition->getToPlaces(), $transition->getLabel()))
                ->setGuardPermission($transition->getGuardPermission())
                ->setGuardExpression($transition->getGuardExpression())
                ->setAutomatic($transition->isAutomatic())
                ->setTimerDelay($transition->getTimerDelay())
                ->setTimerUnit($transition->getTimerUnit())
                ->setMetadata($transition->getMetadata())
                ->setLabelTranslation($transition->getLabelKey(), $transition->getLabelDomain()));
        }
        foreach ($this->matchRules as $rule) {
            $copy->addMatchRule((new WorkflowMatchRule($rule->getParameterKey(), $rule->getParameterValue(), $rule->getSortOrder()))->setMetadata($rule->getMetadata()));
        }

        return $copy;
    }

    private function touch(): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();

        return $this;
    }
}
