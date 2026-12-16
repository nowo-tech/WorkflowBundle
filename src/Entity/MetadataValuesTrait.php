<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;

use function array_is_list;
use function is_array;
use function is_bool;
use function is_float;
use function is_infinite;
use function is_int;
use function is_nan;
use function is_string;
use function json_encode;
use function ksort;
use function preg_match;
use function sprintf;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * Typed metadata of a place or a transition (since 2.5): column `metadata` (JSON, nullable; null = none).
 *
 * The entity only accepts plain data: string keys (lower-case identifiers), values that are strings, numbers, booleans
 * or lists of strings / numbers, at most {@see WorkflowMetadataSchema::MAX_ENCODED_BYTES} bytes of JSON; never an
 * object or a nested structure. Which keys exist and their types is the host's schema
 * ({@see WorkflowMetadataSchema}), checked by the editor, when a version is published and when it is loaded.
 *
 * @internal used by the bundle entities only
 */
trait MetadataValuesTrait
{
    /** @var array<string, bool|float|int|list<bool|float|int|string>|string>|null */
    #[ORM\Column(name: 'metadata', type: Types::JSON, nullable: true)]
    private ?array $metadata = null;

    /**
     * The metadata values ([] when none).
     *
     * @return array<string, bool|float|int|list<bool|float|int|string>|string>
     */
    public function getMetadata(): array
    {
        return $this->metadata ?? [];
    }

    /**
     * Replaces the metadata values; null values are left out.
     *
     * @param array<mixed> $metadata
     *
     * @throws InvalidArgumentException on a key that is not an identifier, an object, a nested structure, NAN / INF or
     *                                  more than the size limit
     */
    public function setMetadata(array $metadata): self
    {
        $clean = [];
        foreach ($metadata as $key => $value) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid workflow metadata key "%s".', (string) $key));
            }
            if ($value === null) {
                continue;
            }
            if (is_array($value)) {
                if (!array_is_list($value)) {
                    throw new InvalidArgumentException(sprintf('The workflow metadata "%s" must be a list, not a map.', $key));
                }
                foreach ($value as $item) {
                    self::assertPlainScalar($key, $item);
                }
            } else {
                self::assertPlainScalar($key, $value);
            }
            $clean[$key] = $value;
        }
        ksort($clean);
        if ($clean !== [] && strlen(json_encode($clean, JSON_THROW_ON_ERROR)) > WorkflowMetadataSchema::MAX_ENCODED_BYTES) {
            throw new InvalidArgumentException(sprintf('The workflow metadata is larger than %d bytes.', WorkflowMetadataSchema::MAX_ENCODED_BYTES));
        }
        /* @var array<string, bool|float|int|string|list<int|float|string|bool>> $clean */
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->metadata = $clean === [] ? null : $clean;

        return $this;
    }

    private static function assertPlainScalar(string $key, mixed $value): void
    {
        if (!(is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && !is_nan($value) && !is_infinite($value)))) {
            throw new InvalidArgumentException(sprintf('The workflow metadata "%s" holds a value that is not a string, a number or a boolean.', $key));
        }
    }
}
