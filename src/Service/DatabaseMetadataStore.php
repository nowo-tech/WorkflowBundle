<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Service;

use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Enum\WorkflowType;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Psr\Log\LoggerInterface;
use Symfony\Component\Workflow\Metadata\MetadataStoreInterface;
use Symfony\Component\Workflow\Transition;

use function implode;
use function is_string;

/**
 * Exposes persisted workflow metadata to Symfony Workflow.
 *
 * Metadata is copied at construction time so the store never keeps a reference to a Doctrine entity.
 */
final class DatabaseMetadataStore implements MetadataStoreInterface
{
    /** Workflow metadata key: true on every workflow built by the bundle (since 1.15). */
    public const BUNDLE_MARKER = 'nowo_workflow';

    /** Workflow metadata key: id of the stored definition version (since 1.15). */
    public const DEFINITION_ID = 'nowo_definition_id';

    /** Workflow metadata key: version number of the stored definition (since 1.15). */
    public const DEFINITION_VERSION = 'nowo_definition_version';

    /** Workflow metadata key: tenant key of the stored definition ('' = global template), since 1.15. */
    public const DEFINITION_TENANT = 'nowo_definition_tenant';

    /** Transition metadata key: permission guard (since 1.15). */
    public const GUARD_PERMISSION = 'nowo_guard_permission';

    /** Transition metadata key: condition guard (since 1.15). */
    public const GUARD_EXPRESSION = 'nowo_guard_expression';

    /** Transition metadata key: automatic transition (since 1.15). */
    public const AUTOMATIC = 'nowo_automatic';

    /** Transition metadata key: timer delay in seconds of a timed transition (since 2.5). */
    public const TIMER_SECONDS = 'nowo_timer_seconds';

    /**
     * Workflow metadata key (since 2.5): the timed transitions, `name => ['from' => list<string>, 'seconds' => int,
     * 'any' => bool]` (`any`: a state machine, where one marked source place is enough).
     */
    public const TIMERS = 'nowo_timers';

    /** Place / transition metadata key: translation key of the label (since 1.16, only when one is set). */
    public const LABEL_KEY = 'label_key';

    /** Place / transition metadata key: translation domain of the label key (since 1.16, `messages` by default). */
    public const LABEL_DOMAIN = 'label_domain';

    /** @var array<string, mixed> */
    private readonly array $workflowMetadata;

    /** @var array<string, string> */
    private readonly array $placeLabels;

    /** @var array<string, array{label_key: string, label_domain: string}> label translations of places and transitions (since 1.16) */
    private readonly array $placeTranslations;

    /** @var array<string, array{label_key: string, label_domain: string}> */
    private readonly array $transitionTranslations;

    /** @var array<string, string> */
    private readonly array $transitionLabels;

    /** @var array<string, array<string, bool|int|string>> guard settings of the transitions that have some (since 1.15) */
    private readonly array $transitionGuards;

    /** @var array<string, array<string, mixed>> typed metadata of the places (since 2.5) */
    private readonly array $placeValues;

    /** @var array<string, array<string, mixed>> typed metadata of the transitions (since 2.5) */
    private readonly array $transitionValues;

    /**
     * Copies the workflow, place and transition labels out of the definition entity.
     *
     * Since 2.5 the typed metadata of places and transitions is checked against the schema here (the definition load):
     * only the keys of the schema whose value fits are exposed, anything else is left out and logged (without values).
     */
    public function __construct(WorkflowDefinition $definition, ?WorkflowMetadataSchema $schema = null, ?LoggerInterface $logger = null)
    {
        $schema ??= new WorkflowMetadataSchema();
        $values = static function (string $scope, string $name, array $metadata) use ($schema, $logger, $definition): array {
            $clean = $schema->sanitize($scope, $metadata, $dropped);
            if ($dropped !== []) {
                $logger?->warning('Workflow "{workflow}": metadata of {scope} "{name}" does not fit the metadata schema; left out: {keys}.', ['bundle' => 'NowoWorkflowBundle', 'workflow' => $definition->getSlug(), 'scope' => $scope, 'name' => $name, 'keys' => implode(', ', $dropped)]);
            }

            return $clean;
        };

        $workflowMetadata = [
            'name' => $definition->getName(),
            'slug' => $definition->getSlug(),
            'type' => $definition->getType()->value,
            // Since 1.15: which stored version runs (tenant isolation, version pinning, audit).
            self::BUNDLE_MARKER      => true,
            self::DEFINITION_ID      => $definition->getId(),
            self::DEFINITION_VERSION => $definition->getVersion(),
            self::DEFINITION_TENANT  => $definition->getTenantKey(),
        ];

        $placeLabels       = [];
        $placeTranslations = [];
        $placeValues       = [];
        foreach ($definition->getPlaces() as $workflowPlace) {
            $placeValues[$workflowPlace->getName()] ??= $values(WorkflowMetadataSchema::SCOPE_PLACE, $workflowPlace->getName(), $workflowPlace->getMetadata());
            $placeLabels[$workflowPlace->getName()] ??= $workflowPlace->getDisplayLabel();
            if ($workflowPlace->getLabelKey() !== null) {
                $placeTranslations[$workflowPlace->getName()] ??= [self::LABEL_KEY => $workflowPlace->getLabelKey(), self::LABEL_DOMAIN => $workflowPlace->getLabelDomain() ?? WorkflowLabelTranslator::DEFAULT_DOMAIN];
            }
        }
        $this->placeLabels       = $placeLabels;
        $this->placeTranslations = $placeTranslations;
        $this->placeValues       = $placeValues;

        $transitionLabels       = [];
        $transitionGuards       = [];
        $transitionTranslations = [];
        $transitionValues       = [];
        $timers                 = [];
        foreach ($definition->getTransitions() as $workflowTransition) {
            $name = $workflowTransition->getName();
            $transitionValues[$name] ??= $values(WorkflowMetadataSchema::SCOPE_TRANSITION, $name, $workflowTransition->getMetadata());
            $seconds = $workflowTransition->getTimerSeconds();
            // Since 2.5: a valid timer only (WorkflowShapeValidator refuses the others at publish time).
            if ($seconds !== null && WorkflowShapeValidator::timerViolation($workflowTransition) === null && !isset($timers[$name])) {
                $timers[$name] = ['from' => $workflowTransition->getFromPlaces(), 'seconds' => $seconds, 'any' => $definition->getType() === WorkflowType::StateMachine];
            } else {
                $seconds = null;
            }
            $transitionLabels[$name] ??= $workflowTransition->getDisplayLabel();
            if ($workflowTransition->getLabelKey() !== null) {
                $transitionTranslations[$name] ??= [self::LABEL_KEY => $workflowTransition->getLabelKey(), self::LABEL_DOMAIN => $workflowTransition->getLabelDomain() ?? WorkflowLabelTranslator::DEFAULT_DOMAIN];
            }
            $guards = array_filter([
                self::GUARD_PERMISSION => $workflowTransition->getGuardPermission(),
                self::GUARD_EXPRESSION => $workflowTransition->getGuardExpression(),
                self::AUTOMATIC        => $workflowTransition->isAutomatic() ?: null,
                self::TIMER_SECONDS    => $seconds,
            ], static fn (bool|int|string|null $value): bool => $value !== null);
            if ($guards !== [] && !isset($transitionGuards[$name])) {
                $transitionGuards[$name] = $guards;
            }
        }
        $this->transitionLabels       = $transitionLabels;
        $this->transitionGuards       = $transitionGuards;
        $this->transitionTranslations = $transitionTranslations;
        $this->transitionValues       = $transitionValues;
        if ($timers !== []) {
            $workflowMetadata[self::TIMERS] = $timers;
        }
        $this->workflowMetadata = $workflowMetadata;
    }

    /**
     * Returns the workflow metadata (name, slug, type).
     *
     * @return array<string, mixed>
     */
    public function getWorkflowMetadata(): array
    {
        return $this->workflowMetadata;
    }

    /**
     * Returns the metadata of a place: the plain `label` and, since 1.16, `label_key` / `label_domain` when the place
     * has a translation key (translate them in your templates, e.g. `workflow_metadata(subject, 'label_key', place)`).
     *
     * @return array<string, mixed>
     */
    public function getPlaceMetadata(string $place): array
    {
        if (!isset($this->placeLabels[$place])) {
            return [];
        }

        return ['label' => $this->placeLabels[$place]] + ($this->placeTranslations[$place] ?? []) + ($this->placeValues[$place] ?? []);
    }

    /**
     * Returns the metadata (label) of a transition.
     *
     * @return array<string, mixed>
     */
    public function getTransitionMetadata(Transition $transition): array
    {
        if (!isset($this->transitionLabels[$transition->getName()])) {
            return [];
        }

        $name = $transition->getName();

        return ['label' => $this->transitionLabels[$name]] + ($this->transitionTranslations[$name] ?? []) + ($this->transitionGuards[$name] ?? []) + ($this->transitionValues[$name] ?? []);
    }

    /**
     * Returns one metadata value of the workflow, a place or a transition.
     */
    public function getMetadata(string $key, string|Transition|null $subject = null): mixed
    {
        if ($subject === null) {
            return $this->getWorkflowMetadata()[$key] ?? null;
        }

        if (is_string($subject)) {
            return $this->getPlaceMetadata($subject)[$key] ?? null;
        }

        return $this->getTransitionMetadata($subject)[$key] ?? null;
    }
}
