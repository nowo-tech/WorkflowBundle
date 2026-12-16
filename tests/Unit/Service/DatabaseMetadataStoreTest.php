<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Service;

use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Entity\WorkflowPlace;
use Nowo\WorkflowBundle\Entity\WorkflowTransition;
use Nowo\WorkflowBundle\Enum\WorkflowTimerUnit;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Nowo\WorkflowBundle\Service\DatabaseMetadataStore;
use Nowo\WorkflowBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Workflow\Transition;

use function json_encode;

use const JSON_THROW_ON_ERROR;

final class DatabaseMetadataStoreTest extends TestCase
{
    public function testMetadataForWorkflowPlaceAndTransition(): void
    {
        $definition = new WorkflowDefinition('Order', 'order', 'draft', 'App\\Entity\\Order');
        $definition->addPlace(new WorkflowPlace('draft', 'Draft', 0));
        $definition->addTransition(new WorkflowTransition('approve', ['draft'], ['approved'], 'Approve'));

        $store = new DatabaseMetadataStore($definition);

        self::assertSame('order', $store->getMetadata('slug'));
        self::assertSame('Draft', $store->getMetadata('label', 'draft'));
        self::assertSame('Approve', $store->getMetadata('label', new Transition('approve', ['draft'], ['approved'])));
        self::assertNull($store->getMetadata('missing', 'unknown'));
    }

    public function testGetWorkflowPlaceAndTransitionMetadataArrays(): void
    {
        $definition = new WorkflowDefinition('Order', 'order', 'draft', 'App\\Entity\\Order');
        $definition->addPlace(new WorkflowPlace('draft', null, 0));

        $store = new DatabaseMetadataStore($definition);

        self::assertSame('order', $store->getWorkflowMetadata()['slug']);
        self::assertSame(['label' => 'draft'], $store->getPlaceMetadata('draft'));
        self::assertSame([], $store->getPlaceMetadata('missing'));
        self::assertSame([], $store->getTransitionMetadata(new Transition('x', [], [])));
    }

    public function testMetadataIsSnapshottedAndDoesNotFollowLaterEntityChanges(): void
    {
        $place      = new WorkflowPlace('draft', 'Draft', 0);
        $transition = new WorkflowTransition('approve', ['draft'], ['approved'], 'Approve');
        $definition = new WorkflowDefinition('Order', 'order', 'draft', 'App\\Entity\\Order');
        $definition->addPlace($place);
        $definition->addTransition($transition);

        $store = new DatabaseMetadataStore($definition);

        $definition->setName('Renamed');
        $place->setLabel('Changed');
        $transition->setLabel('Changed');

        self::assertSame('Order', $store->getMetadata('name'));
        self::assertSame('Draft', $store->getMetadata('label', 'draft'));
        self::assertSame('Approve', $store->getMetadata('label', new Transition('approve', ['draft'], ['approved'])));
    }

    public function testTypedMetadataAndTimersSince25(): void
    {
        $definition = new WorkflowDefinition('Order', 'order', 'draft', 'App\\Entity\\Order');
        $definition->addPlace((new WorkflowPlace('draft', null, 0))->setMetadata(['sla_hours' => 4, 'color' => 'far too long a colour', 'gone' => 1]));
        $definition->addPlace(new WorkflowPlace('sent', null, 1));
        $remind = (new WorkflowTransition('remind', ['draft'], ['sent']))->setTimer(2, WorkflowTimerUnit::Hours);
        $remind->setMetadata(['topics' => ['a', 'b']]);
        $definition->addTransition($remind);
        $definition->addTransition((new WorkflowTransition('invalid_timer', ['draft'], ['sent']))->setTimerDelay(0));
        $definition->addTransition((new WorkflowTransition('remind', ['sent'], ['draft']))->setTimer(1));

        $schema = WorkflowMetadataSchema::fromConfig([
            'places'      => ['sla_hours' => ['type' => 'int'], 'color' => ['type' => 'string', 'max_length' => 8]],
            'transitions' => ['topics' => ['type' => 'list']],
        ]);
        $logger = new RecordingLogger();
        $store  = new DatabaseMetadataStore($definition, $schema, $logger);

        self::assertSame(['label' => 'draft', 'sla_hours' => 4], $store->getPlaceMetadata('draft'));
        self::assertSame(['label' => 'sent'], $store->getPlaceMetadata('sent'));
        self::assertSame(['label' => 'remind', DatabaseMetadataStore::TIMER_SECONDS => 7200, 'topics' => ['a', 'b']], $store->getTransitionMetadata(new Transition('remind', ['draft'], ['sent'])));
        self::assertSame(['label' => 'invalid_timer'], $store->getTransitionMetadata(new Transition('invalid_timer', ['draft'], ['sent'])), 'an invalid timer is ignored at load');
        self::assertSame(['remind' => ['from' => ['draft'], 'seconds' => 7200, 'any' => true]], $store->getWorkflowMetadata()[DatabaseMetadataStore::TIMERS], 'the first transition of a name wins');
        self::assertCount(1, $logger->records);
        self::assertStringNotContainsString('far too long', json_encode($logger->records, JSON_THROW_ON_ERROR), 'values are never logged');

        // Without a schema no typed metadata is exposed, and a workflow without timers has no timer map.
        $plain = new DatabaseMetadataStore($definition);
        self::assertSame(['label' => 'draft'], $plain->getPlaceMetadata('draft'));
        self::assertArrayNotHasKey(DatabaseMetadataStore::TIMERS, (new DatabaseMetadataStore(new WorkflowDefinition('X', 'x', 'a', 'App\\X')))->getWorkflowMetadata());
    }
}
