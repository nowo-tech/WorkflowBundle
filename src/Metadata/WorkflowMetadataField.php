<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Metadata;

use InvalidArgumentException;

use function array_is_list;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_infinite;
use function is_int;
use function is_nan;
use function is_string;
use function mb_strlen;
use function preg_match;
use function sprintf;
use function str_starts_with;

/**
 * One typed key of the place or transition metadata schema (since 2.5, `nowo_workflow.metadata`).
 *
 * Types: `string` (up to `max_length` characters), `int` and `float` (within `min` / `max`), `bool`, and `list` (up to
 * `max_items` items of `item_type` `string` or `int`). Never an object or a nested structure. `editable_when_locked`
 * lets a tenant edit the key of a structure-locked workflow (labels, conditions and timer delays always are).
 */
final readonly class WorkflowMetadataField
{
    public const TYPES = ['string', 'int', 'float', 'bool', 'list'];

    public const ITEM_TYPES = ['string', 'int'];

    /** Key names: lower-case identifiers; `label*` and `nowo_*` are reserved for the bundle's own metadata. */
    public const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

    public const MAX_STRING_LENGTH = 1024;

    public const MAX_LIST_ITEMS = 200;

    /**
     * @param string $type one of {@see self::TYPES}
     * @param string $itemType one of {@see self::ITEM_TYPES}
     *
     * @throws InvalidArgumentException on an invalid name, type or limit
     */
    public function __construct(
        public string $name,
        public string $type,
        public int $maxLength = 255,
        public int $maxItems = 20,
        public string $itemType = 'string',
        public int|float|null $min = null,
        public int|float|null $max = null,
        public bool $required = false,
        public bool $editableWhenLocked = false,
        public ?string $label = null,
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || str_starts_with($name, 'label') || str_starts_with($name, 'nowo_')) {
            throw new InvalidArgumentException(sprintf('Invalid workflow metadata key "%s": use a lower-case identifier that does not start with "label" or "nowo_".', $name));
        }
        if (!in_array($type, self::TYPES, true) || !in_array($itemType, self::ITEM_TYPES, true)) {
            throw new InvalidArgumentException(sprintf('Workflow metadata key "%s": unknown type.', $name));
        }
        if ($maxLength < 1 || $maxLength > self::MAX_STRING_LENGTH || $maxItems < 1 || $maxItems > self::MAX_LIST_ITEMS) {
            throw new InvalidArgumentException(sprintf('Workflow metadata key "%s": max_length is 1 to %d and max_items 1 to %d.', $name, self::MAX_STRING_LENGTH, self::MAX_LIST_ITEMS));
        }
        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException(sprintf('Workflow metadata key "%s": min is greater than max.', $name));
        }
    }

    /**
     * Builds a field from its configuration node.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(string $name, array $config): self
    {
        $type     = $config['type'] ?? 'string';
        $itemType = $config['item_type'] ?? 'string';
        $min      = $config['min'] ?? null;
        $max      = $config['max'] ?? null;
        $label    = $config['label'] ?? null;

        return new self(
            $name,
            is_string($type) && in_array($type, self::TYPES, true) ? $type : throw new InvalidArgumentException(sprintf('Workflow metadata key "%s": unknown type.', $name)),
            is_int($config['max_length'] ?? null) ? $config['max_length'] : 255,
            is_int($config['max_items'] ?? null) ? $config['max_items'] : 20,
            is_string($itemType) && in_array($itemType, self::ITEM_TYPES, true) ? $itemType : throw new InvalidArgumentException(sprintf('Workflow metadata key "%s": unknown type.', $name)),
            is_int($min) || is_float($min) ? $min : null,
            is_int($max) || is_float($max) ? $max : null,
            ($config['required'] ?? false) === true,
            ($config['editable_when_locked'] ?? false) === true,
            is_string($label) && $label !== '' ? $label : null,
        );
    }

    /**
     * Why a value does not fit this key (null = it fits). Null is "no value": refused only when the key is required.
     */
    public function violation(mixed $value): ?string
    {
        if ($value === null) {
            return $this->required ? sprintf('"%s" is required.', $this->name) : null;
        }

        return match ($this->type) {
            'string' => is_string($value) && mb_strlen($value) <= $this->maxLength ? null : sprintf('"%s" must be a text of at most %d characters.', $this->name, $this->maxLength),
            'bool'   => is_bool($value) ? null : sprintf('"%s" must be true or false.', $this->name),
            'int'    => is_int($value) ? $this->rangeViolation($value) : sprintf('"%s" must be a whole number.', $this->name),
            'float'  => (is_int($value) || is_float($value)) && (!is_float($value) || !is_nan($value) && !is_infinite($value)) ? $this->rangeViolation($value) : sprintf('"%s" must be a number.', $this->name),
            default  => $this->listViolation($value),
        };
    }

    private function rangeViolation(int|float $value): ?string
    {
        if (($this->min !== null && $value < $this->min) || ($this->max !== null && $value > $this->max)) {
            return sprintf('"%s" must be between %s and %s.', $this->name, $this->min ?? '-∞', $this->max ?? '∞');
        }

        return null;
    }

    private function listViolation(mixed $value): ?string
    {
        $message = sprintf('"%s" must be a list of at most %d %s items%s.', $this->name, $this->maxItems, $this->itemType === 'int' ? 'whole-number' : 'text', $this->itemType === 'string' ? sprintf(' of at most %d characters', $this->maxLength) : '');
        if (!is_array($value) || !array_is_list($value) || count($value) > $this->maxItems) {
            return $message;
        }
        foreach ($value as $item) {
            $fits = $this->itemType === 'int' ? is_int($item) : is_string($item) && $item !== '' && mb_strlen($item) <= $this->maxLength;
            if (!$fits) {
                return $message;
            }
        }

        return null;
    }
}
