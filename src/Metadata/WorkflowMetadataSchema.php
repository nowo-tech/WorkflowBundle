<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Metadata;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Entity\WorkflowDefinition;

use function array_keys;
use function count;
use function is_array;
use function is_string;
use function json_encode;
use function sprintf;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * The typed metadata of places and transitions (since 2.5, `nowo_workflow.metadata.places` / `.transitions`): which
 * keys an editor may set on a place or a transition, their type and their size limits.
 *
 * Validated when a definition is saved (editor), published, cloned published or reinstated ({@see violations()}),
 * and again every time a definition is loaded to build its workflow ({@see sanitize()}: a value that no longer fits the
 * schema, or a key the schema no longer has, is left out of the workflow metadata and logged, the workflow still runs).
 * The stored value of one place or transition never exceeds {@see self::MAX_ENCODED_BYTES} bytes of JSON.
 *
 * Immutable and request-independent (FrankenPHP worker mode, kernel reset false).
 */
final readonly class WorkflowMetadataSchema
{
    public const SCOPE_PLACE = 'place';

    public const SCOPE_TRANSITION = 'transition';

    /** Most keys per scope. */
    public const MAX_KEYS = 32;

    /** Largest JSON encoding of the metadata of one place or transition. */
    public const MAX_ENCODED_BYTES = 8192;

    /** @var array<string, WorkflowMetadataField> */
    private array $places;

    /** @var array<string, WorkflowMetadataField> */
    private array $transitions;

    /**
     * @param list<WorkflowMetadataField> $places
     * @param list<WorkflowMetadataField> $transitions
     */
    public function __construct(array $places = [], array $transitions = [])
    {
        $this->places      = $this->index($places);
        $this->transitions = $this->index($transitions);
    }

    /**
     * Builds the schema from the `nowo_workflow.metadata` configuration.
     *
     * @param array{places?: array<string, array<string, mixed>>, transitions?: array<string, array<string, mixed>>} $config
     */
    public static function fromConfig(array $config): self
    {
        $build = static function (array $nodes): array {
            $fields = [];
            foreach ($nodes as $name => $node) {
                $fields[] = WorkflowMetadataField::fromConfig((string) $name, is_array($node) ? $node : []);
            }

            return $fields;
        };

        return new self($build($config['places'] ?? []), $build($config['transitions'] ?? []));
    }

    public function isEmpty(string $scope): bool
    {
        return $this->fields($scope) === [];
    }

    /**
     * @return array<string, WorkflowMetadataField>
     */
    public function fields(string $scope): array
    {
        return $scope === self::SCOPE_PLACE ? $this->places : $this->transitions;
    }

    /**
     * The keys a structure lock freezes (every key without `editable_when_locked`).
     *
     * @return list<string>
     */
    public function lockedKeys(string $scope): array
    {
        $keys = [];
        foreach ($this->fields($scope) as $name => $field) {
            if (!$field->editableWhenLocked) {
                $keys[] = $name;
            }
        }

        return $keys;
    }

    /**
     * Why the metadata of one place or transition does not fit the schema ([] = it fits).
     *
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    public function validate(string $scope, array $values): array
    {
        $fields     = $this->fields($scope);
        $violations = [];
        foreach ($values as $key => $value) {
            if (!is_string($key) || !isset($fields[$key])) {
                $violations[] = sprintf('Unknown metadata key "%s".', (string) $key);
            }
        }
        foreach ($fields as $name => $field) {
            $violation = $field->violation($values[$name] ?? null);
            if ($violation !== null) {
                $violations[] = $violation;
            }
        }
        if ($violations === [] && $values !== [] && strlen(json_encode($values, JSON_THROW_ON_ERROR)) > self::MAX_ENCODED_BYTES) {
            $violations[] = sprintf('The metadata is larger than %d bytes.', self::MAX_ENCODED_BYTES);
        }

        return $violations;
    }

    /**
     * Only the keys of the schema whose value fits (what the built workflow exposes); $dropped lists the others.
     *
     * @param array<mixed> $values
     * @param list<string> $dropped
     *
     * @param-out list<string> $dropped
     *
     * @return array<string, bool|float|int|list<int|string>|string>
     */
    public function sanitize(string $scope, array $values, ?array &$dropped = null): array
    {
        $dropped = [];
        $fields  = $this->fields($scope);
        $clean   = [];
        foreach ($values as $key => $value) {
            $key = (string) $key;
            if (!isset($fields[$key]) || $value === null || $fields[$key]->violation($value) !== null) {
                $dropped[] = $key;

                continue;
            }
            /* @var bool|float|int|string|list<int|string> $value */
            $clean[$key] = $value;
        }

        return $clean;
    }

    /**
     * Every violation of a definition's places and transitions, prefixed with the place or transition name.
     *
     * @return list<string>
     */
    public function violations(WorkflowDefinition $definition): array
    {
        $violations = [];
        foreach ($definition->getPlaces() as $place) {
            foreach ($this->validate(self::SCOPE_PLACE, $place->getMetadata()) as $violation) {
                $violations[] = sprintf('Place "%s": %s', $place->getName(), $violation);
            }
        }
        foreach ($definition->getTransitions() as $transition) {
            foreach ($this->validate(self::SCOPE_TRANSITION, $transition->getMetadata()) as $violation) {
                $violations[] = sprintf('Transition "%s": %s', $transition->getName(), $violation);
            }
        }

        return $violations;
    }

    /**
     * @param list<WorkflowMetadataField> $fields
     *
     * @return array<string, WorkflowMetadataField>
     */
    private function index(array $fields): array
    {
        if (count($fields) > self::MAX_KEYS) {
            throw new InvalidArgumentException(sprintf('A workflow metadata schema has at most %d keys per scope.', self::MAX_KEYS));
        }
        $indexed = [];
        foreach ($fields as $field) {
            $indexed[$field->name] = $field;
        }

        return $indexed;
    }

    /**
     * @return list<string>
     */
    public function keys(string $scope): array
    {
        return array_keys($this->fields($scope));
    }
}
