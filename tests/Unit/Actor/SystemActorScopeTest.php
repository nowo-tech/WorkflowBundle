<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Actor;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Actor\SystemActorScope;
use Nowo\WorkflowBundle\Contract\WorkflowActorProviderInterface;
use Nowo\WorkflowBundle\Model\WorkflowActorRef;
use Nowo\WorkflowBundle\Tenancy\TenancyContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Since 2.5: the system actor port (distinct from users, restored after every call, nothing kept in worker mode).
 */
final class SystemActorScopeTest extends TestCase
{
    #[Test]
    public function itRunsAsASystemActorAndRestoresThePreviousOne(): void
    {
        $scope = new SystemActorScope();
        $id    = static fn (): ?string => $scope->current()?->id;
        self::assertNull($id());

        $seen = $scope->runAs(WorkflowActorRef::system('mailer'), static function () use ($scope, $id): array {
            $outer = $id();
            $inner = $scope->runAs(WorkflowActorRef::system('import'), $id);

            return [$outer, $inner, $id()];
        });

        self::assertSame(['system:mailer', 'system:import', 'system:mailer'], $seen);
        self::assertNull($id());
    }

    #[Test]
    public function theActorIsRestoredWhenTheOperationThrows(): void
    {
        $scope  = new SystemActorScope();
        $caught = null;
        try {
            $scope->runAs(WorkflowActorRef::system('mailer'), static function (): never {
                throw new RuntimeException('boom');
            });
        } catch (Throwable $exception) {
            $caught = $exception;
        }
        self::assertInstanceOf(RuntimeException::class, $caught);
        self::assertNull($scope->current());
    }

    #[Test]
    public function aPersonCannotBeRunAs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new SystemActorScope())->runAs(new WorkflowActorRef('system:mailer'), static fn (): null => null);
    }

    #[Test]
    public function resetForgetsEverything(): void
    {
        $scope = new SystemActorScope();
        $scope->runAs(WorkflowActorRef::system('mailer'), static function () use ($scope): void {
            $scope->reset();
            self::assertNull($scope->current());
        });
        self::assertNull($scope->current());
    }

    #[Test]
    public function theTenancyContextPrefersTheSystemActorAndNeverTrustsTheProviderFlag(): void
    {
        $provider = new class implements WorkflowActorProviderInterface {
            public ?WorkflowActorRef $actor = null;

            public function currentActor(): ?WorkflowActorRef
            {
                return $this->actor;
            }
        };
        $scope   = new SystemActorScope();
        $context = new TenancyContext(null, null, $provider, $scope);

        $current = static fn (): ?WorkflowActorRef => $context->currentActor();
        self::assertNull($current());
        $bob             = new WorkflowActorRef('bob');
        $provider->actor = $bob;
        self::assertSame($bob, $current());

        // A provider cannot make a system actor: the flag is dropped.
        $provider->actor = WorkflowActorRef::system('forged');
        $forged          = (new TenancyContext(null, null, $provider, $scope))->currentActor();
        self::assertSame(['system:forged', false], [$forged?->id, $forged?->system]);

        $inside = $scope->runAs(WorkflowActorRef::system('workflow_timer'), static fn (): array => [$context->currentActor()?->id, $context->currentActor()?->system]);
        self::assertSame(['system:workflow_timer', true], $inside);

        self::assertNull((new TenancyContext())->currentActor());
    }
}
