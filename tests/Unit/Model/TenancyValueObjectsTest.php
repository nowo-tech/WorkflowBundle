<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Model;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Entity\WorkflowSubjectPin;
use Nowo\WorkflowBundle\Model\WorkflowActorRef;
use Nowo\WorkflowBundle\Model\WorkflowMarkingView;
use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;
use Nowo\WorkflowBundle\Model\WorkflowSubjectVariables;
use Nowo\WorkflowBundle\Model\WorkflowTenant;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

use function range;
use function str_repeat;

use const INF;
use const NAN;

final class TenancyValueObjectsTest extends TestCase
{
    /**
     * @return iterable<string, array{callable(): object}>
     */
    public static function invalid(): iterable
    {
        yield 'empty tenant' => [static fn (): object => new WorkflowTenant('')];
        yield 'long tenant' => [static fn (): object => new WorkflowTenant(str_repeat('a', 129))];
        yield 'control tenant' => [static fn (): object => new WorkflowTenant("a\nb")];
        yield 'empty subject ref' => [static fn (): object => new WorkflowSubjectRef('')];
        yield 'long subject ref' => [static fn (): object => new WorkflowSubjectRef(str_repeat('a', 129))];
        yield 'empty actor' => [static fn (): object => new WorkflowActorRef('')];
        yield 'NUL actor' => [static fn (): object => new WorkflowActorRef("a\0")];
        yield 'variable name' => [static fn (): object => new WorkflowSubjectVariables(['Days' => 1])];
        yield 'variable index' => [static fn (): object => new WorkflowSubjectVariables([1])];
        yield 'object value' => [static fn (): object => new WorkflowSubjectVariables(['days' => new stdClass()])];
        yield 'map value' => [static fn (): object => new WorkflowSubjectVariables(['days' => ['a' => 1]])];
        yield 'NAN' => [static fn (): object => new WorkflowSubjectVariables(['days' => NAN])];
        yield 'INF' => [static fn (): object => new WorkflowSubjectVariables(['days' => INF])];
        yield 'long string' => [static fn (): object => new WorkflowSubjectVariables(['type' => str_repeat('a', 1025)])];
        // Since 2.5: list variables.
        yield 'list too long' => [static fn (): object => new WorkflowSubjectVariables(['ids' => range(1, 201)])];
        yield 'list with null' => [static fn (): object => new WorkflowSubjectVariables(['ids' => [1, null]])];
        yield 'list with list' => [static fn (): object => new WorkflowSubjectVariables(['ids' => [[1]]])];
        yield 'list with object' => [static fn (): object => new WorkflowSubjectVariables(['ids' => [new stdClass()]])];
        yield 'mixed list' => [static fn (): object => new WorkflowSubjectVariables(['ids' => [1, 'a']])];
        yield 'list with NAN' => [static fn (): object => new WorkflowSubjectVariables(['ids' => [NAN]])];
        yield 'list with long string' => [static fn (): object => new WorkflowSubjectVariables(['ids' => [str_repeat('a', 1025)]])];
        yield 'system actor name' => [static fn (): object => WorkflowActorRef::system('Bad Name')];
        yield 'empty system actor name' => [static fn (): object => WorkflowActorRef::system('')];
    }

    /**
     * @param callable(): object $factory
     */
    #[Test]
    #[DataProvider('invalid')]
    public function invalidValuesAreRefused(callable $factory): void
    {
        $this->expectException(InvalidArgumentException::class);
        $factory();
    }

    #[Test]
    public function validValues(): void
    {
        self::assertSame('org-a', (new WorkflowTenant('org-a'))->key);
        self::assertSame('', WorkflowTenant::storageKey(null));
        self::assertNull(WorkflowTenant::fromStorageKey(''));
        self::assertSame('x', WorkflowTenant::fromStorageKey('x')?->key);
        self::assertSame('leave-1', (new WorkflowSubjectRef('leave-1'))->id);
        self::assertSame('bob', (new WorkflowActorRef('bob'))->id);

        $variables = new WorkflowSubjectVariables(['days' => 2, 'manager' => null]);
        self::assertTrue($variables->has('manager'));
        self::assertFalse($variables->has('type'));
        self::assertNull($variables->get('type'));
        self::assertSame(['days' => 2, 'manager' => null], $variables->all());
        self::assertFalse($variables->isList('days'));
        self::assertSame([], $variables->lists());

        // Since 2.5: lists of one scalar type; get() / all() keep returning scalars only.
        $lists = new WorkflowSubjectVariables(['days' => 2, 'topics' => ['a', 'b'], 'ids' => [1, 2.5], 'empty' => []]);
        self::assertTrue($lists->has('topics'));
        self::assertTrue($lists->isList('topics'));
        self::assertTrue($lists->isList('empty'));
        self::assertFalse($lists->isList('missing'));
        self::assertSame(['a', 'b'], $lists->getList('topics'));
        self::assertSame([], $lists->getList('days'));
        self::assertSame([], $lists->getList('missing'));
        self::assertNull($lists->get('topics'));
        self::assertSame(['days' => 2], $lists->all());
        self::assertSame(['topics' => ['a', 'b'], 'ids' => [1, 2.5], 'empty' => []], $lists->lists());
        self::assertCount(200, (new WorkflowSubjectVariables(['ids' => range(1, 200)]))->getList('ids'));

        $system = WorkflowActorRef::system('workflow_timer');
        self::assertSame('system:workflow_timer', $system->id);
        self::assertTrue($system->system);
        self::assertFalse((new WorkflowActorRef('system:x'))->system);

        $pin = new WorkflowSubjectPin('org-a', 'leave', 'leave-1', new WorkflowDefinition('Leave', 'leave', 'a', 'App\\Leave'));
        self::assertNull($pin->getId());
        self::assertSame(['org-a', 'leave', 'leave-1', 'leave'], [$pin->getTenantKey(), $pin->getWorkflowSlug(), $pin->getSubjectRef(), $pin->getDefinition()->getSlug()]);

        $marking = new WorkflowMarkingView('leave', 1, null, []);
        self::assertSame('', $marking->place());
        self::assertFalse($marking->has('requested'));
    }
}
