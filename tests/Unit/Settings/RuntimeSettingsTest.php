<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Settings;

use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\WorkflowBundle\Controller\DashboardController;
use Nowo\WorkflowBundle\Controller\WorkflowDefinitionController;
use Nowo\WorkflowBundle\DependencyInjection\Configuration;
use Nowo\WorkflowBundle\DependencyInjection\NowoWorkflowExtension;
use Nowo\WorkflowBundle\Settings\ConfiguredWorkflowConfigProvider;
use Nowo\WorkflowBundle\Settings\InstanceSettingsWorkflowConfigProvider;
use Nowo\WorkflowBundle\Settings\WorkflowConfig;
use Nowo\WorkflowBundle\Settings\WorkflowConfigProviderInterface;
use Nowo\WorkflowBundle\Settings\WorkflowRuntimeSettingsSection;
use Nowo\WorkflowBundle\Settings\WorkflowSettings;
use Nowo\WorkflowBundle\Tests\Support\RecordingInstanceSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Validator\Constraints\Range;

use function array_filter;
use function array_keys;
use function array_map;
use function array_pop;
use function array_values;
use function iterator_to_array;
use function json_encode;
use function sort;

use const JSON_THROW_ON_ERROR;

/**
 * REQ-RUNTIME-004: the settings port, its providers, the Instance Settings section, the declared settings and the
 * extension wiring.
 */
#[CoversClass(WorkflowConfig::class)]
#[CoversClass(ConfiguredWorkflowConfigProvider::class)]
#[CoversClass(InstanceSettingsWorkflowConfigProvider::class)]
#[CoversClass(WorkflowRuntimeSettingsSection::class)]
#[CoversClass(WorkflowSettings::class)]
#[CoversClass(NowoWorkflowExtension::class)]
final class RuntimeSettingsTest extends TestCase
{
    public function testNoOverrideByDefault(): void
    {
        self::assertNull((new WorkflowConfig())->listPageSize);
        self::assertNull((new ConfiguredWorkflowConfigProvider())->current()->listPageSize);
    }

    public function testEveryValueIsValidated(): void
    {
        self::assertSame(50, (new WorkflowConfig(50))->listPageSize);
        self::assertSame(WorkflowConfig::MIN_LIST_PAGE_SIZE, (new WorkflowConfig(0))->listPageSize, 'a stored 0 never switches pagination off');
        self::assertSame(WorkflowConfig::MIN_LIST_PAGE_SIZE, (new WorkflowConfig(-5))->listPageSize);
        self::assertSame(WorkflowConfig::MAX_LIST_PAGE_SIZE, (new WorkflowConfig(10_000_000))->listPageSize);
        foreach (['50', 50.5, true, [], null, ''] as $notAnInteger) {
            self::assertNull((new WorkflowConfig($notAnInteger))->listPageSize);
        }
    }

    public function testInstanceSettingsProviderReadsTheStoreOnEveryCall(): void
    {
        $settings = new RecordingInstanceSettings();
        $provider = new InstanceSettingsWorkflowConfigProvider($settings);

        self::assertNull($provider->current()->listPageSize, 'an empty field means no override');

        $settings->values = ['workflow.list_page_size' => 75];
        self::assertSame(75, $provider->current()->listPageSize);

        $settings->values = ['workflow.list_page_size' => 99_999_999];
        self::assertSame(WorkflowConfig::MAX_LIST_PAGE_SIZE, $provider->current()->listPageSize);

        $settings->values = ['workflow.list_page_size' => 'many'];
        self::assertNull($provider->current()->listPageSize);
    }

    public function testOnlyRuntimeKeysAreRead(): void
    {
        $settings = new RecordingInstanceSettings(['workflow.security.access_roles' => 0, 'workflow.secret' => 'x']);
        (new InstanceSettingsWorkflowConfigProvider($settings))->current();

        self::assertSame(array_map(static fn (string $key): string => 'workflow.' . $key, WorkflowSettings::runtimeKeys()), $settings->keys);
        self::assertSame([], $settings->secretKeys);
    }

    public function testAStoreThatCannotBeReadFallsBackAndLogsTheClassOnly(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string|Stringable, array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $message, $context];
            }
        };
        $settings = new RecordingInstanceSettings([], new RuntimeException('detail that must not leak'));

        self::assertNull((new InstanceSettingsWorkflowConfigProvider($settings, $logger))->current()->listPageSize);
        self::assertSame(['exception_class' => RuntimeException::class], $logger->records[0][2]);
        self::assertStringNotContainsString('must not leak', json_encode($logger->records, JSON_THROW_ON_ERROR));

        // No logger: still falls back.
        self::assertNull((new InstanceSettingsWorkflowConfigProvider($settings))->current()->listPageSize);
    }

    public function testDeclaredSettingsAndRuntimeKeys(): void
    {
        self::assertSame(WorkflowSettings::SETTINGS, WorkflowSettings::settings());
        self::assertSame(['list_page_size'], WorkflowSettings::runtimeKeys());
        self::assertSame([], $this->keysWhere('secret', true));
        self::assertSame(['list_page_size'], $this->keysWhere('env_only', false));

        // Rule 6: resource limits, security controls and wiring stay env-only.
        $envOnly = $this->keysWhere('env_only', true);
        foreach (['security.access_roles', 'tenancy.tenant_resolver', 'runtime.concurrency.retry_after', 'guards.max_automatic_transitions', 'web_ui.enabled'] as $key) {
            self::assertContains($key, $envOnly);
        }
    }

    public function testDeclaredSettingsAreEveryConfigurationKey(): void
    {
        $tree     = (new Configuration())->getConfigTreeBuilder()->buildTree();
        $leaves   = $this->leaves($tree);
        $declared = array_map(static fn (array $setting): string => $setting['config'], array_values(WorkflowSettings::SETTINGS));

        sort($leaves);
        sort($declared);
        self::assertSame($leaves, $declared, 'docs/CONFIGURATION.md and WorkflowSettings::SETTINGS list every configuration key');
    }

    public function testSectionDeclaresTheRuntimeFieldsOnly(): void
    {
        $section = new WorkflowRuntimeSettingsSection();
        self::assertSame('workflow', $section->getName());
        self::assertSame('NowoWorkflowBundle', $section->getTranslationDomain());
        self::assertSame('settings.workflow.label', $section->getLabel());
        self::assertSame('settings.workflow.intro', $section->getIntro());
        self::assertSame('tabler:list-details', $section->getIcon());

        $fields = iterator_to_array($section->getFields(), false);
        self::assertSame(WorkflowSettings::runtimeKeys(), array_map(static fn (SettingField $field): string => $field->name, $fields));
        $ranges = array_values(array_filter($fields[0]->constraints, static fn (mixed $constraint): bool => $constraint instanceof Range));
        self::assertSame([WorkflowConfig::MIN_LIST_PAGE_SIZE, WorkflowConfig::MAX_LIST_PAGE_SIZE], [$ranges[0]->min, $ranges[0]->max]);
    }

    public function testExtensionDefaultsToTheConfiguredProvider(): void
    {
        $container = $this->loaded([]);

        self::assertSame(ConfiguredWorkflowConfigProvider::class, (string) $container->getAlias(WorkflowConfigProviderInterface::class));
        self::assertTrue($container->getAlias(WorkflowConfigProviderInterface::class)->isPublic());
        self::assertFalse($container->hasDefinition(WorkflowRuntimeSettingsSection::class));
        self::assertFalse($container->hasDefinition(InstanceSettingsWorkflowConfigProvider::class));
        $this->assertConsumersGetThePort($container);
    }

    public function testExtensionRegistersTheInstanceSettingsProviderAndSectionOnOptIn(): void
    {
        $container = $this->loaded(['runtime_settings' => ['source' => 'instance_settings']]);

        self::assertSame(InstanceSettingsWorkflowConfigProvider::class, (string) $container->getAlias(WorkflowConfigProviderInterface::class));
        self::assertTrue($container->getDefinition(WorkflowRuntimeSettingsSection::class)->hasTag(NowoInstanceSettingsBundle::SECTION_TAG));
        self::assertTrue($container->hasDefinition(ConfiguredWorkflowConfigProvider::class));
        $this->assertConsumersGetThePort($container);
    }

    public function testOptInWithoutInstanceSettingsFailsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('nowo-tech/instance-settings-bundle is not installed');
        $container = new ContainerBuilder();

        (new NowoWorkflowExtension('App\\Missing\\InstanceSettingsInterface'))
            ->load([[] + ['runtime_settings' => ['source' => 'instance_settings']]], $container);
    }

    public function testUnknownSourceIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [[] + ['runtime_settings' => ['source' => 'database']]]);
    }

    private function assertConsumersGetThePort(ContainerBuilder $container): void
    {
        foreach ([DashboardController::class, WorkflowDefinitionController::class] as $consumer) {
            $settings = $container->getDefinition($consumer)->getArgument('$settings');
            self::assertInstanceOf(Reference::class, $settings, $consumer);
            self::assertSame(WorkflowConfigProviderInterface::class, (string) $settings, $consumer);
        }
    }

    /**
     * @return list<string>
     */
    private function keysWhere(string $flag, bool $value): array
    {
        return array_keys(array_filter(WorkflowSettings::settings(), static fn (array $setting): bool => $setting[$flag] === $value));
    }

    /**
     * @return list<string>
     */
    private function leaves(NodeInterface $root): array
    {
        $leaves = [];
        $stack  = [[$root, '']];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            if ($node instanceof PrototypedArrayNode && $node->getPrototype() instanceof ArrayNode) {
                $stack[] = [$node->getPrototype(), $path . '.*'];
            } elseif ($node instanceof ArrayNode && !$node instanceof PrototypedArrayNode) {
                foreach ($node->getChildren() as $name => $child) {
                    $stack[] = [$child, $path === '' ? $name : $path . '.' . $name];
                }
            } else {
                $leaves[] = $path;
            }
        }

        return $leaves;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function loaded(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();

        (new NowoWorkflowExtension())->load([[] + $config], $container);

        return $container;
    }
}
