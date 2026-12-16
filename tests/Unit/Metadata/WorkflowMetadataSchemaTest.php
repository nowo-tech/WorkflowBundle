<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Metadata;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Entity\WorkflowPlace;
use Nowo\WorkflowBundle\Entity\WorkflowTransition;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataField;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

use function array_map;
use function range;
use function str_repeat;

use const INF;
use const NAN;

/**
 * Since 2.5: the typed metadata of places and transitions (schema at definition load, validation at save).
 */
final class WorkflowMetadataSchemaTest extends TestCase
{
    /**
     * @return iterable<string, array{callable(): mixed}>
     */
    public static function invalidFields(): iterable
    {
        yield 'upper-case name' => [static fn (): mixed => new WorkflowMetadataField('Sla', 'int')];
        yield 'leading digit' => [static fn (): mixed => new WorkflowMetadataField('1sla', 'int')];
        yield 'label prefix' => [static fn (): mixed => new WorkflowMetadataField('label_x', 'string')];
        yield 'nowo prefix' => [static fn (): mixed => new WorkflowMetadataField('nowo_timers', 'string')];
        yield 'long name' => [static fn (): mixed => new WorkflowMetadataField(str_repeat('a', 65), 'string')];
        yield 'unknown type' => [static fn (): mixed => new WorkflowMetadataField('x', 'object')];
        yield 'unknown item type' => [static fn (): mixed => new WorkflowMetadataField('x', 'list', itemType: 'bool')];
        yield 'max_length 0' => [static fn (): mixed => new WorkflowMetadataField('x', 'string', maxLength: 0)];
        yield 'max_length too big' => [static fn (): mixed => new WorkflowMetadataField('x', 'string', maxLength: 1025)];
        yield 'max_items 0' => [static fn (): mixed => new WorkflowMetadataField('x', 'list', maxItems: 0)];
        yield 'max_items too big' => [static fn (): mixed => new WorkflowMetadataField('x', 'list', maxItems: 201)];
        yield 'min over max' => [static fn (): mixed => new WorkflowMetadataField('x', 'int', min: 5, max: 1)];
        yield 'config unknown type' => [static fn (): mixed => WorkflowMetadataField::fromConfig('x', ['type' => 'map'])];
        yield 'config unknown item type' => [static fn (): mixed => WorkflowMetadataField::fromConfig('x', ['type' => 'list', 'item_type' => 'float'])];
        yield 'too many keys' => [static fn (): mixed => new WorkflowMetadataSchema(array_map(static fn (int $i): WorkflowMetadataField => new WorkflowMetadataField('k' . $i, 'bool'), range(1, 33)))];
    }

    /**
     * @param callable(): mixed $factory
     */
    #[Test]
    #[DataProvider('invalidFields')]
    public function anInvalidSchemaFailsAtDefinitionLoad(callable $factory): void
    {
        $this->expectException(InvalidArgumentException::class);
        $factory();
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, mixed, bool}>
     */
    public static function values(): iterable
    {
        yield 'string ok' => ['string', [], 'red', true];
        yield 'string too long' => ['string', ['max_length' => 3], 'reds', false];
        yield 'string multibyte fits' => ['string', ['max_length' => 3], 'ñññ', true];
        yield 'string not a string' => ['string', [], 1, false];
        yield 'bool ok' => ['bool', [], false, true];
        yield 'bool not a bool' => ['bool', [], 'true', false];
        yield 'int ok' => ['int', ['min' => 1, 'max' => 10], 10, true];
        yield 'int below' => ['int', ['min' => 1], 0, false];
        yield 'int above' => ['int', ['max' => 10], 11, false];
        yield 'int float' => ['int', [], 1.5, false];
        yield 'int numeric string' => ['int', [], '1', false];
        yield 'float int ok' => ['float', ['min' => 0.5], 1, true];
        yield 'float ok' => ['float', ['max' => 2.5], 2.5, true];
        yield 'float above' => ['float', ['max' => 2.5], 2.6, false];
        yield 'float NAN' => ['float', [], NAN, false];
        yield 'float INF' => ['float', [], INF, false];
        yield 'float string' => ['float', [], '1.0', false];
        yield 'list ok' => ['list', ['max_items' => 2], ['a', 'b'], true];
        yield 'list empty' => ['list', [], [], true];
        yield 'list too many' => ['list', ['max_items' => 2], ['a', 'b', 'c'], false];
        yield 'list map' => ['list', [], ['a' => 'b'], false];
        yield 'list not a list' => ['list', [], 'a', false];
        yield 'list wrong item' => ['list', [], [1], false];
        yield 'list empty item' => ['list', [], [''], false];
        yield 'list long item' => ['list', ['max_length' => 2], ['abc'], false];
        yield 'list object item' => ['list', [], [new stdClass()], false];
        yield 'int list ok' => ['list', ['item_type' => 'int'], [1, 2], true];
        yield 'int list string item' => ['list', ['item_type' => 'int'], ['1'], false];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('values')]
    public function valuesAreTypeChecked(string $type, array $config, mixed $value, bool $valid): void
    {
        $field = WorkflowMetadataField::fromConfig('key', ['type' => $type] + $config);
        self::assertSame($valid, $field->violation($value) === null);
    }

    #[Test]
    public function theSchemaValidatesAndSanitizes(): void
    {
        $schema = WorkflowMetadataSchema::fromConfig([ // @phpstan-ignore argument.type (a non-array node is read as [])
            'places'      => ['sla_hours' => ['type' => 'int', 'min' => 1, 'required' => true, 'editable_when_locked' => true, 'label' => 'SLA'], 'color' => ['type' => 'string', 'max_length' => 8, 'label' => ''], 'odd' => 'not an array'],
            'transitions' => ['topics' => ['type' => 'list', 'max_items' => 2]],
        ]);

        self::assertFalse($schema->isEmpty(WorkflowMetadataSchema::SCOPE_PLACE));
        self::assertSame(['sla_hours', 'color', 'odd'], $schema->keys(WorkflowMetadataSchema::SCOPE_PLACE));
        self::assertSame(['color', 'odd'], $schema->lockedKeys(WorkflowMetadataSchema::SCOPE_PLACE));
        self::assertSame('SLA', $schema->fields(WorkflowMetadataSchema::SCOPE_PLACE)['sla_hours']->label);
        self::assertNull($schema->fields(WorkflowMetadataSchema::SCOPE_PLACE)['color']->label);
        self::assertSame('string', $schema->fields(WorkflowMetadataSchema::SCOPE_PLACE)['odd']->type);
        self::assertSame(['topics'], $schema->keys(WorkflowMetadataSchema::SCOPE_TRANSITION));

        self::assertSame([], $schema->validate(WorkflowMetadataSchema::SCOPE_PLACE, ['sla_hours' => 4]));
        self::assertSame(['"sla_hours" is required.'], $schema->validate(WorkflowMetadataSchema::SCOPE_PLACE, []));
        self::assertSame(['Unknown metadata key "nope".'], $schema->validate(WorkflowMetadataSchema::SCOPE_PLACE, ['sla_hours' => 1, 'nope' => 1]));
        self::assertSame(['Unknown metadata key "0".'], $schema->validate(WorkflowMetadataSchema::SCOPE_TRANSITION, [0 => 'x']));
        self::assertSame(['"sla_hours" must be between 1 and ∞.'], $schema->validate(WorkflowMetadataSchema::SCOPE_PLACE, ['sla_hours' => 0]));

        $dropped = null;
        self::assertSame(['sla_hours' => 2], $schema->sanitize(WorkflowMetadataSchema::SCOPE_PLACE, ['sla_hours' => 2, 'color' => 'far too long', 'gone' => 1, 'odd' => null], $dropped));
        self::assertSame(['color', 'gone', 'odd'], $dropped);

        self::assertTrue((new WorkflowMetadataSchema())->isEmpty(WorkflowMetadataSchema::SCOPE_TRANSITION));
        self::assertSame([], WorkflowMetadataSchema::fromConfig([])->keys(WorkflowMetadataSchema::SCOPE_PLACE));
    }

    #[Test]
    public function theEncodedSizeIsLimited(): void
    {
        $fields = array_map(static fn (int $i): WorkflowMetadataField => new WorkflowMetadataField('k' . $i, 'string', maxLength: 1024), range(1, 9));
        $schema = new WorkflowMetadataSchema([], $fields);
        $values = [];
        foreach (range(1, 9) as $i) {
            $values['k' . $i] = str_repeat('a', 1000);
        }

        self::assertSame(['The metadata is larger than 8192 bytes.'], $schema->validate(WorkflowMetadataSchema::SCOPE_TRANSITION, $values));
    }

    #[Test]
    public function definitionViolationsNameThePlaceOrTransition(): void
    {
        $schema     = WorkflowMetadataSchema::fromConfig(['places' => ['sla' => ['type' => 'int']], 'transitions' => ['notify' => ['type' => 'bool']]]);
        $definition = new WorkflowDefinition('Leave', 'leave', 'draft', 'App\\Leave');
        $definition->addPlace((new WorkflowPlace('draft'))->setMetadata(['sla' => 'x']));
        $transition = new WorkflowTransition('submit', ['draft'], ['draft']);
        $transition->setMetadata(['notify' => 1]);
        $definition->addTransition($transition);

        self::assertSame(['Place "draft": "sla" must be a whole number.', 'Transition "submit": "notify" must be true or false.'], $schema->violations($definition));
    }

    #[Test]
    public function entitiesStoreOnlyPlainValues(): void
    {
        $place = new WorkflowPlace('draft');
        self::assertSame([], $place->getMetadata());
        $place->setMetadata(['b' => [1, 'x'], 'a' => true, 'c' => null, 'd' => 1.5]);
        self::assertSame(['a' => true, 'b' => [1, 'x'], 'd' => 1.5], $place->getMetadata());
        $place->setMetadata(['c' => null]);
        self::assertSame([], $place->getMetadata());

        foreach ([[1 => 'x'], ['Bad' => 1], ['a' => new stdClass()], ['a' => ['k' => 'v']], ['a' => [[1]]], ['a' => NAN], ['a' => [INF]], ['a' => str_repeat('x', 8200)]] as $invalid) {
            try {
                $place->setMetadata($invalid);
                self::fail('Invalid metadata stored.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $place->getMetadata());
            }
        }
    }
}
