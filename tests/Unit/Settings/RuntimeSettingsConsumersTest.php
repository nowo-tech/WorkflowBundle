<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Settings;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\WorkflowBundle\Controller\DashboardController;
use Nowo\WorkflowBundle\Controller\WorkflowDefinitionController;
use Nowo\WorkflowBundle\DependencyInjection\Configuration;
use Nowo\WorkflowBundle\Repository\WorkflowDefinitionRepository;
use Nowo\WorkflowBundle\Service\DatabaseWorkflowRegistry;
use Nowo\WorkflowBundle\Service\WorkflowDefinitionBuilder;
use Nowo\WorkflowBundle\Service\WorkflowGraphPresenter;
use Nowo\WorkflowBundle\Settings\WorkflowConfig;
use Nowo\WorkflowBundle\Tests\Support\ControllerContainerFactory;
use Nowo\WorkflowBundle\Tests\Support\MutableWorkflowConfigProvider;
use Nowo\WorkflowBundle\Tests\Support\RecordingLogger;
use Nowo\WorkflowBundle\Tests\Support\WorkflowPageFixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * REQ-RUNTIME-004: the two list controllers ask the settings port on every request, with no container rebuild.
 */
#[CoversClass(DashboardController::class)]
#[CoversClass(WorkflowDefinitionController::class)]
final class RuntimeSettingsConsumersTest extends TestCase
{
    public function testTheDashboardAsksThePortOnEveryRequestWithoutARebuild(): void
    {
        $sizes      = [];
        $repository = $this->repository($sizes);
        $provider   = new MutableWorkflowConfigProvider();

        $controller = new DashboardController($repository, WorkflowPageFixtures::factory(), 20, settings: $provider);
        $controller->setContainer(ControllerContainerFactory::create());

        $controller->index(Request::create('/'));
        $provider->config = new WorkflowConfig(75);
        $controller->index(Request::create('/'));
        $provider->config = new WorkflowConfig(0);
        $controller->index(Request::create('/'));
        $provider->config = new WorkflowConfig();
        $controller->index(Request::create('/'));

        self::assertSame([20, 75, 1, 20], $sizes, 'no override: configured; stored: clamped; a stored 0 is never "load all"');
    }

    public function testTheDefinitionsListAsksThePortOnEveryRequestWithoutARebuild(): void
    {
        $sizes      = [];
        $repository = $this->repository($sizes);
        $provider   = new MutableWorkflowConfigProvider();

        $controller = new WorkflowDefinitionController(
            $repository,
            $this->createMock(EntityManagerInterface::class),
            new DatabaseWorkflowRegistry($this->createMock(WorkflowDefinitionRepository::class), new WorkflowDefinitionBuilder()),
            new WorkflowGraphPresenter(),
            new IdentityTranslator(),
            WorkflowPageFixtures::factory(),
            20,
            null,
            Configuration::DEFAULT_TEMPLATES,
            new RecordingLogger(),
            settings: $provider,
        );
        $controller->setContainer(ControllerContainerFactory::create());

        $controller->index(Request::create('/definitions'));
        $provider->config = new WorkflowConfig(500);
        $controller->index(Request::create('/definitions'));
        $provider->config = new WorkflowConfig();
        $controller->index(Request::create('/definitions'));

        self::assertSame([20, 500, 20], $sizes);
    }

    /**
     * @param list<int> $sizes the page size of every paginateByName call
     *
     * @return MockObject&WorkflowDefinitionRepository
     */
    private function repository(array &$sizes): MockObject
    {
        $repository = $this->createMock(WorkflowDefinitionRepository::class);
        $repository->method('paginateByName')->willReturnCallback(static function (int $page, int $size) use (&$sizes): array {
            $sizes[] = $size;

            return ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'page_size' => $size];
        });
        $repository->method('countEnabled')->willReturn(0);

        return $repository;
    }
}
