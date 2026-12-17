<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Integration\Tenancy;

use Composer\InstalledVersions;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Nowo\WorkflowBundle\Actor\SystemActorScope;
use Nowo\WorkflowBundle\Audit\AfterCommitDispatcher;
use Nowo\WorkflowBundle\Contract\WorkflowDefinitionCatalogInterface;
use Nowo\WorkflowBundle\Contract\WorkflowRuntimeInterface;
use Nowo\WorkflowBundle\Contract\WorkflowSlugResolverInterface;
use Nowo\WorkflowBundle\Contract\WorkflowSystemActorInterface;
use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Nowo\WorkflowBundle\Contract\WorkflowVersionManagerInterface;
use Nowo\WorkflowBundle\DependencyInjection\NowoWorkflowExtension;
use Nowo\WorkflowBundle\Doctrine\WorkflowEntityManager;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Nowo\WorkflowBundle\NowoWorkflowBundle;
use Nowo\WorkflowBundle\Service\DatabaseWorkflowRegistry;
use Nowo\WorkflowBundle\Service\WorkflowApplicator;
use Nowo\WorkflowBundle\Service\WorkflowResolver;
use Nowo\WorkflowBundle\Service\WorkflowVersioning;
use Nowo\WorkflowBundle\Tenancy\SubjectPinStore;
use Nowo\WorkflowBundle\Tenancy\TenancyContext;
use Nowo\WorkflowBundle\Tests\Integration\Tenancy\Domain\LeaveRequest;
use Nowo\WorkflowBundle\Tests\Support\RecordingLogger;
use Nowo\WorkflowBundle\Tests\Support\Tenancy\AnyUserTokenListener;
use Nowo\WorkflowBundle\Tests\Support\Tenancy\ArrayCsrfTokenStorage;
use Nowo\WorkflowBundle\Tests\Support\Tenancy\FixedSlugResolver;
use Nowo\WorkflowBundle\Tests\Support\Tenancy\HostRuntime;
use Nowo\WorkflowBundle\Tests\Support\Tenancy\HostSubjectLoader;
use Nowo\WorkflowBundle\Tests\Support\Tenancy\HostTenancyPorts;
use Nowo\WorkflowBundle\Tests\Support\Tenancy\RecordingAuditListener;
use Nowo\WorkflowBundle\Tests\Support\Tenancy\RecordingVersioningDecorator;
use Nowo\WorkflowBundle\Timer\RunDueWorkflowTimersHandler;
use Nowo\WorkflowBundle\Timer\TimerScheduleSubscriber;
use Nowo\WorkflowBundle\Timer\WorkflowTimerStore;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function array_keys;
use function dirname;
use function str_starts_with;
use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function sys_get_temp_dir;

use const PHP_VERSION_ID;

/**
 * Kernel of the 1.15 tenancy tests (no services resetter between requests: requests go straight to http_kernel).
 *
 * - `tenancy`: standard host, one SQLite connection, every tenancy / guard port and the audit event, the UI mounted
 *   under `/organizations/{uuid}/settings/workflow` (web_ui.path_prefix, Beacon's shape);
 * - `tenancy-locked`: `tenancy` with `tenancy.lock_clone_structure` (1.16);
 * - `tenancy-relations`: `tenancy` plus host entities with relations (an expense claim with ManyToOne to an employee
 *   and to the bundle's definition), the shape of a host whose entities point at each other and at a bundle row;
 * - `tenancy-ddd`: DDD host, the bundle's XML mapping on a dedicated `workflow` manager and connection, the host's
 *   subject on the default one;
 * - `plain`: no tenancy port at all (the 1.14 behaviour), UI at `/workflow`;
 * - `host-runtime`: `plain` plus the host's own WorkflowRuntimeInterface;
 * - `tenancy-host-ports`: `tenancy` plus a host decorator of WorkflowVersionManagerInterface (the only versioning
 *   port since 2.0) and the host's own WorkflowSlugResolverInterface (1.17);
 * - `tenancy-timers`: `tenancy` plus timed transitions (2.5), a subject loader and a mock clock (`clock`);
 * - `tenancy-timers-locked`: `tenancy-timers` with `tenancy.lock_clone_structure` and a metadata schema (2.5).
 */
final class TenancyTestKernel extends Kernel
{
    use MicroKernelTrait;

    public const CACHE_ROOT = '/nowo-workflow-tenancy-kernel';

    public const PREFIX = '/organizations/{uuid}/settings';

    public function __construct(private readonly string $variant, bool $debug = false, private readonly bool $flushAfterApply = true)
    {
        parent::__construct('test', $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        yield new DoctrineBundle();
        yield new NowoUiKitBundle();
        yield new NowoFormKitBundle();
        yield new NowoWorkflowBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Audit ZMC-M1: records, before the unused private services are removed, whether the timers' message handler was
     * autoconfigured and which tags it got (parameters `test.timer_handler.*`, read by TimerHandlerMessengerKernelTest).
     */
    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                if (!$container->hasDefinition(RunDueWorkflowTimersHandler::class)) {
                    return;
                }
                $definition = $container->getDefinition(RunDueWorkflowTimersHandler::class);
                $container->setParameter('test.timer_handler.autoconfigured', $definition->isAutoconfigured());
                $container->setParameter('test.timer_handler.tags', array_keys($definition->getTags()));
            }
        }, PassConfig::TYPE_BEFORE_REMOVING);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . self::CACHE_ROOT . '/cache/' . $this->variant . ($this->debug ? '-debug' : '') . ($this->flushAfterApply ? '-flush' : '');
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . self::CACHE_ROOT . '/logs';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'tenancy_kernel_test_secret',
            'test'                 => true,
            'session'              => ['handler_id' => null, 'storage_factory_id' => 'session.storage.factory.mock_file'],
            'http_method_override' => false,
            'translator'           => ['fallbacks' => ['en']],
        ]);

        $orm = [];
        if (PHP_VERSION_ID >= 80400 && str_starts_with((string) InstalledVersions::getVersion('doctrine/doctrine-bundle'), '2.')) {
            $orm['enable_native_lazy_objects'] = true;
        }
        $host = ['Host' => ['type' => 'xml', 'dir' => __DIR__ . '/mapping', 'prefix' => 'Nowo\\WorkflowBundle\\Tests\\Integration\\Tenancy\\Domain', 'is_bundle' => false]];

        $workflow = [
            'runtime'  => ['flush_after_apply' => $this->flushAfterApply],
            'security' => ['access_roles' => ['ROLE_ADMIN']],
        ];

        if ($this->variant === 'tenancy-ddd') {
            $container->extension('doctrine', [
                'dbal' => ['default_connection' => 'default', 'connections' => ['default' => ['url' => 'sqlite:///:memory:'], 'workflow' => ['url' => 'sqlite:///:memory:']]],
                'orm'  => $orm + [
                    'default_entity_manager' => 'default',
                    'entity_managers'        => [
                        'default'  => ['connection' => 'default', 'mappings' => $host],
                        'workflow' => ['connection' => 'workflow', 'mappings' => ['NowoWorkflowBundle' => ['type' => 'xml', 'dir' => NowoWorkflowExtension::XML_MAPPING_DIR, 'prefix' => 'Nowo\\WorkflowBundle\\Entity', 'is_bundle' => false]]],
                    ],
                ],
            ]);
            $workflow['connection'] = 'workflow';
            $workflow['doctrine']   = ['entity_manager' => 'workflow', 'register_mapping' => false];
        } else {
            if ($this->variant === 'tenancy-relations') {
                $host['HostRelations'] = ['type' => 'xml', 'dir' => __DIR__ . '/relations-mapping', 'prefix' => 'Nowo\\WorkflowBundle\\Tests\\Integration\\Tenancy\\Relations', 'is_bundle' => false];
            }
            $container->extension('doctrine', [
                'dbal' => ['url' => 'sqlite:///:memory:'],
                'orm'  => $orm + ['mappings' => $host],
            ]);
        }

        $services = $container->services();
        $services->set('logger', RecordingLogger::class)->public();
        $services->set('security.token_storage', TokenStorage::class)->public();
        $services->set('security.authorization_checker', AuthorizationChecker::class)
            ->args([
                service('security.token_storage'),
                inline_service(AccessDecisionManager::class)->args([[inline_service(RoleHierarchyVoter::class)->args([inline_service(RoleHierarchy::class)->args([[]])])]]),
            ])
            ->public();
        $services->set(AnyUserTokenListener::class)->args([service('security.token_storage')])->tag('kernel.event_subscriber');
        $services->set('security.csrf.token_storage', ArrayCsrfTokenStorage::class)->public();
        $services->set(RecordingAuditListener::class)->tag('kernel.event_subscriber')->public();
        foreach ([WorkflowApplicator::class, WorkflowResolver::class, DatabaseWorkflowRegistry::class, WorkflowVersioning::class, SubjectPinStore::class, WorkflowEntityManager::class] as $id) {
            $services->alias('test.' . $id, $id)->public();
        }

        $services->alias('test.' . WorkflowRuntimeInterface::class, WorkflowRuntimeInterface::class)->public();
        $services->alias('test.' . WorkflowSlugResolverInterface::class, WorkflowSlugResolverInterface::class)->public();
        $services->alias('test.' . WorkflowVersionManagerInterface::class, WorkflowVersionManagerInterface::class)->public();
        $services->alias('test.' . WorkflowDefinitionCatalogInterface::class, WorkflowDefinitionCatalogInterface::class)->public();
        if ($this->variant === 'tenancy-host-ports') {
            $services->set('app.workflow_versioning_audit', RecordingVersioningDecorator::class)
                ->decorate(WorkflowVersionManagerInterface::class)
                ->args([service('.inner')])
                ->public();
            $services->set('app.workflow_slug_resolver', FixedSlugResolver::class);
            $services->alias(WorkflowSlugResolverInterface::class, 'app.workflow_slug_resolver');
        }
        if ($this->variant === 'host-runtime') {
            $services->set('app.workflow_runtime', HostRuntime::class);
            $services->alias(WorkflowRuntimeInterface::class, 'app.workflow_runtime');
        }

        if (str_starts_with($this->variant, 'tenancy')) {
            $services->alias('test.' . AfterCommitDispatcher::class, AfterCommitDispatcher::class)->public();
            $services->set('app.workflow_tenancy', HostTenancyPorts::class);
            $workflow['tenancy'] = [
                'tenant_resolver'            => 'app.workflow_tenancy',
                'subject_reference_resolver' => 'app.workflow_tenancy',
                'subject_classes'            => [LeaveRequest::class => 'status'],
                'ui'                         => ['tenant_resolver' => 'app.workflow_tenancy', 'action_checker' => 'app.workflow_tenancy'],
            ];
            $workflow['web_ui'] = ['path_prefix' => self::PREFIX . '/workflow'];
            $workflow['guards'] = ['permission_checker' => 'app.workflow_tenancy', 'variables_provider' => 'app.workflow_tenancy', 'max_automatic_transitions' => 5];
            if ($this->variant === 'tenancy-locked' || $this->variant === 'tenancy-timers-locked') {
                // 1.16: tenant clones keep the template's places and transitions.
                $workflow['tenancy']['lock_clone_structure'] = true;
            }
            if (str_starts_with($this->variant, 'tenancy-timers')) {
                // 2.5: timed transitions, the system actor, typed metadata.
                $services->set('app.workflow_subject_loader', HostSubjectLoader::class)->args([service('doctrine')]);
                $services->set('clock', MockClock::class)->args(['2026-01-05 09:00:00', 'UTC'])->public();
                $workflow['timers'] = ['enabled' => true, 'subject_loader' => 'app.workflow_subject_loader', 'batch_size' => 3];
                if ($this->variant === 'tenancy-timers-no-concurrency') {
                    // ZLE-I-1: timers refuse a workflow without concurrency control.
                    $workflow['runtime']['concurrency'] = ['workflows' => ['leave' => 'none']];
                }
                $workflow['metadata'] = [
                    'places'      => ['sla_hours' => ['type' => 'int', 'min' => 1, 'editable_when_locked' => true], 'color' => ['type' => 'string', 'max_length' => 16]],
                    'transitions' => ['topics' => ['type' => 'list', 'max_items' => 3, 'editable_when_locked' => true], 'notify' => ['type' => 'bool']],
                ];
                foreach ([WorkflowTimersInterface::class, WorkflowTimerStore::class, TimerScheduleSubscriber::class, TenancyContext::class, SystemActorScope::class, WorkflowSystemActorInterface::class, WorkflowMetadataSchema::class] as $id) {
                    $services->alias('test.' . $id, $id)->public();
                }
            }
        }

        $container->extension('nowo_workflow', $workflow);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        // The host prefix with its variables is the bundle's web_ui.path_prefix.
        $routes->import('@NowoWorkflowBundle/Resources/config/routes.yaml');
    }
}
