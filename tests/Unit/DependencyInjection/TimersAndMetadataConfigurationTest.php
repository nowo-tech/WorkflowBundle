<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\DependencyInjection;

use Nowo\WorkflowBundle\Actor\SystemActorScope;
use Nowo\WorkflowBundle\Contract\WorkflowSystemActorInterface;
use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Nowo\WorkflowBundle\DependencyInjection\Configuration;
use Nowo\WorkflowBundle\DependencyInjection\NowoWorkflowExtension;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Nowo\WorkflowBundle\Timer\RunDueWorkflowTimersHandler;
use Nowo\WorkflowBundle\Timer\TimerScheduleSubscriber;
use Nowo\WorkflowBundle\Timer\WorkflowTimerRunner;
use Nowo\WorkflowBundle\Timer\WorkflowTimerStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

use function array_fill_keys;
use function array_map;
use function range;

/**
 * Since 2.5: the `timers` and `metadata` configuration and their services.
 */
final class TimersAndMetadataConfigurationTest extends TestCase
{
    #[Test]
    public function defaultsAreOff(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[]]);

        self::assertSame(['enabled' => false, 'subject_loader' => null, 'batch_size' => 100, 'lease_seconds' => 300, 'retry_after' => 60, 'max_attempts' => 5, 'max_overdue_hours' => 0, 'actor' => 'workflow_timer'], $config['timers']);
        self::assertSame(['places' => [], 'transitions' => []], $config['metadata']);
    }

    #[Test]
    public function aMetadataSchemaIsNormalised(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'metadata' => ['places' => ['sla_hours' => ['type' => 'int', 'min' => 1]], 'transitions' => ['topics' => ['type' => 'list', 'max_items' => 5]]],
        ]]);

        self::assertSame('int', $config['metadata']['places']['sla_hours']['type']);
        self::assertEqualsWithDelta(1.0, $config['metadata']['places']['sla_hours']['min'], 0.0);
        self::assertSame(5, $config['metadata']['transitions']['topics']['max_items']);
        self::assertSame(['topics'], WorkflowMetadataSchema::fromConfig($config['metadata'])->keys(WorkflowMetadataSchema::SCOPE_TRANSITION));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'timers without loader' => [['timers' => ['enabled' => true], 'tenancy' => ['tenant_resolver' => 'a', 'subject_reference_resolver' => 'b']]];
        yield 'timers without references' => [['timers' => ['enabled' => true, 'subject_loader' => 'app.loader']]];
        yield 'batch size 0' => [['timers' => ['batch_size' => 0]]];
        yield 'lease too short' => [['timers' => ['lease_seconds' => 5]]];
        yield 'bad actor' => [['timers' => ['actor' => 'Workflow Timer']]];
        yield 'unknown type' => [['metadata' => ['places' => ['x' => ['type' => 'object']]]]];
        yield 'reserved key' => [['metadata' => ['places' => ['label_x' => ['type' => 'string']]]]];
        yield 'nowo key' => [['metadata' => ['transitions' => ['nowo_timers' => ['type' => 'string']]]]];
        yield 'min over max' => [['metadata' => ['places' => ['x' => ['type' => 'int', 'min' => 5, 'max' => 1]]]]];
        yield 'max_items too big' => [['metadata' => ['places' => ['x' => ['type' => 'list', 'max_items' => 500]]]]];
        yield 'too many keys' => [['metadata' => ['places' => array_fill_keys(array_map(static fn (int $i): string => 'k' . $i, range(1, 33)), ['type' => 'bool'])]]];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('invalid')]
    public function invalidConfigurationFailsTheBuild(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [$config]);
    }

    #[Test]
    public function servicesAreRegisteredOnlyWithTimersEnabled(): void
    {
        $off = $this->load([]);
        self::assertFalse($off->getParameter('nowo_workflow.timers.enabled'));
        self::assertFalse($off->hasDefinition(WorkflowTimerRunner::class));
        self::assertFalse($off->hasAlias(WorkflowTimersInterface::class));
        self::assertTrue($off->hasDefinition(SystemActorScope::class), 'the system actor port exists without timers');
        self::assertTrue($off->hasAlias(WorkflowSystemActorInterface::class));
        self::assertTrue($off->hasDefinition(WorkflowMetadataSchema::class));

        $on = $this->load(['timers' => ['enabled' => true, 'subject_loader' => 'app.loader', 'batch_size' => 7, 'max_attempts' => 9], 'tenancy' => ['tenant_resolver' => 'app.t', 'subject_reference_resolver' => 'app.r', 'ui' => ['tenant_resolver' => 'app.t', 'action_checker' => 'app.t']]]);
        self::assertTrue($on->getParameter('nowo_workflow.timers.enabled'));
        foreach ([WorkflowTimerStore::class, TimerScheduleSubscriber::class, WorkflowTimerRunner::class, RunDueWorkflowTimersHandler::class] as $id) {
            self::assertTrue($on->hasDefinition($id), $id);
        }
        self::assertSame(WorkflowTimerRunner::class, (string) $on->getAlias(WorkflowTimersInterface::class));
        self::assertSame('app.loader', (string) $on->getDefinition(WorkflowTimerRunner::class)->getArgument(5));
        self::assertSame(7, $on->getDefinition(WorkflowTimerRunner::class)->getArgument(11));
        self::assertSame(9, $on->getDefinition(WorkflowTimerRunner::class)->getArgument(16));
        // REQ-SF-003: the handler is registered by Messenger's autoconfiguration of #[AsMessageHandler], not by a manual tag.
        self::assertTrue($on->getDefinition(RunDueWorkflowTimersHandler::class)->isAutoconfigured());
        self::assertFalse($on->getDefinition(RunDueWorkflowTimersHandler::class)->hasTag('messenger.message_handler'));
        $attributes = (new ReflectionClass(RunDueWorkflowTimersHandler::class))->getAttributes();
        self::assertSame(['Symfony\\Component\\Messenger\\Attribute\\AsMessageHandler'], array_map(static fn (ReflectionAttribute $a): string => $a->getName(), $attributes));
        self::assertTrue($on->getDefinition(TimerScheduleSubscriber::class)->hasTag('kernel.event_subscriber'));
    }

    /**
     * Audit ZMC-M1: without symfony/messenger the handler is not autoconfigured, so FrameworkBundle's autoconfiguration of
     * #[AsMessageHandler] never loads the missing attribute class (the container compiles, as in 2.5.0).
     */
    #[Test]
    public function theHandlerIsAutoconfiguredOnlyWhenMessengerIsInstalled(): void
    {
        $config = ['timers' => ['enabled' => true, 'subject_loader' => 'app.loader'], 'tenancy' => ['tenant_resolver' => 'app.t', 'subject_reference_resolver' => 'app.r', 'ui' => ['tenant_resolver' => 'app.t', 'action_checker' => 'app.t']]];

        $without = $this->load($config, 'App\\Missing\\AsMessageHandler')->getDefinition(RunDueWorkflowTimersHandler::class);
        self::assertFalse($without->isAutoconfigured());
        self::assertFalse($without->hasTag('messenger.message_handler'));

        self::assertTrue($this->load($config, AsMessageHandler::class)->getDefinition(RunDueWorkflowTimersHandler::class)->isAutoconfigured());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config, string $messageHandlerAttribute = AsMessageHandler::class): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new NowoWorkflowExtension(messageHandlerAttribute: $messageHandlerAttribute));
        $container->getExtension('nowo_workflow')->load([$config], $container);

        return $container;
    }
}
