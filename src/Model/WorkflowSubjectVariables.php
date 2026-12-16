<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Model;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Contract\WorkflowSubjectVariablesProviderInterface;

use function array_is_list;
use function array_key_exists;
use function count;
use function is_array;
use function is_bool;
use function is_float;
use function is_infinite;
use function is_int;
use function is_nan;
use function is_string;
use function preg_match;
use function sprintf;
use function strlen;

/**
 * Whitelisted scalar facts of a subject that transition conditions may read (since 1.15), e.g.
 * `['days' => 2, 'type' => 'vacation']`, returned by
 * {@see WorkflowSubjectVariablesProviderInterface}.
 *
 * Only scalars and null: a condition can never reach an object, a method or a property of the subject.
 *
 * Since 2.5 a value may also be a list of scalars of one type (strings, numbers or booleans; no null, at most
 * {@see self::MAX_LIST_ITEMS} items), e.g. `['interests' => ['reports', 'time']]`, for the `in` operator of conditions
 * (`'reports' in interests`). A list variable is only read by `in`; {@see get()} and {@see all()} keep answering scalars
 * only (a list reads as null there), {@see getList()} and {@see lists()} return the lists.
 */
final readonly class WorkflowSubjectVariables
{
    /** Variable names: lower-case identifiers, as in the condition language. */
    public const NAME_PATTERN = '/^[a-z_][a-z0-9_]{0,63}$/D';

    /** Longest string value (longer values are refused). */
    public const MAX_STRING_LENGTH = 1024;

    /** Most items of a list variable (since 2.5). */
    public const MAX_LIST_ITEMS = 200;

    /** @var array<string, bool|float|int|string|null> */
    private array $values;

    /** @var array<string, list<bool|float|int|string>> */
    private array $lists;

    /**
     * @param array<mixed> $values
     *
     * @throws InvalidArgumentException on an invalid name, a value that is neither a scalar, null nor a list of scalars
     *                                  of one type, NAN/INF, an over-long string or an over-long list
     */
    public function __construct(array $values)
    {
        $checked = [];
        $lists   = [];
        foreach ($values as $name => $value) {
            if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid workflow variable name "%s".', (string) $name));
            }
            if (is_array($value)) {
                $lists[$name] = $this->checkedList($name, $value);

                continue;
            }
            $checked[$name] = $this->checkedScalar($name, $value, 'must be a scalar, null or a list of scalars');
        }
        $this->values = $checked;
        $this->lists  = $lists;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values) || array_key_exists($name, $this->lists);
    }

    /**
     * Whether the variable is a list (since 2.5).
     */
    public function isList(string $name): bool
    {
        return array_key_exists($name, $this->lists);
    }

    /**
     * The items of a list variable ([] for an unknown or scalar variable), since 2.5.
     *
     * @return list<bool|float|int|string>
     */
    public function getList(string $name): array
    {
        return $this->lists[$name] ?? [];
    }

    /**
     * The list variables (since 2.5).
     *
     * @return array<string, list<bool|float|int|string>>
     */
    public function lists(): array
    {
        return $this->lists;
    }

    public function get(string $name): bool|float|int|string|null
    {
        return $this->values[$name] ?? null;
    }

    /**
     * @return array<string, bool|float|int|string|null>
     */
    public function all(): array
    {
        return $this->values;
    }

    /**
     * @param array<mixed> $list
     *
     * @return list<bool|float|int|string>
     */
    private function checkedList(string $name, array $list): array
    {
        if (!array_is_list($list) || count($list) > self::MAX_LIST_ITEMS) {
            throw new InvalidArgumentException(sprintf('The workflow variable "%s" must be a list of at most %d items.', $name, self::MAX_LIST_ITEMS));
        }
        $items = [];
        $kind  = null;
        foreach ($list as $item) {
            $item = $this->checkedScalar($name, $item, 'must hold only strings, numbers or booleans');
            if ($item === null) {
                throw new InvalidArgumentException(sprintf('The workflow variable "%s" must hold only strings, numbers or booleans.', $name));
            }
            $itemKind = is_bool($item) ? 'bool' : (is_string($item) ? 'string' : 'number');
            $kind ??= $itemKind;
            if ($itemKind !== $kind) {
                throw new InvalidArgumentException(sprintf('The items of the workflow variable "%s" must all have the same type.', $name));
            }
            $items[] = $item;
        }

        return $items;
    }

    private function checkedScalar(string $name, mixed $value, string $expectation): bool|float|int|string|null
    {
        if (!($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value))) {
            throw new InvalidArgumentException(sprintf('The workflow variable "%s" %s.', $name, $expectation));
        }
        if (is_float($value) && (is_nan($value) || is_infinite($value))) {
            throw new InvalidArgumentException(sprintf('The workflow variable "%s" must be a finite number.', $name));
        }
        if (is_string($value) && strlen($value) > self::MAX_STRING_LENGTH) {
            throw new InvalidArgumentException(sprintf('The workflow variable "%s" is longer than %d bytes.', $name, self::MAX_STRING_LENGTH));
        }

        return $value;
    }
}
