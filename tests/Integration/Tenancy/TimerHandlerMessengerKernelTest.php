<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Integration\Tenancy;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

use function class_exists;

/**
 * Audit ZMC-M1: a host with timers enabled and FrameworkBundle compiles its container with or without symfony/messenger.
 * With Messenger the timers' handler is autoconfigured into a `messenger.message_handler`; without it (the CI job
 * "Timers without symfony/messenger" removes the package and runs this group) the handler is neither autoconfigured
 * nor tagged, as in 2.5.0.
 */
#[Group('messenger-optional')]
final class TimerHandlerMessengerKernelTest extends TestCase
{
    #[Test]
    public function theContainerCompilesAndTheHandlerFollowsMessengerAvailability(): void
    {
        $kernel = new TenancyTestKernel('tenancy-timers', true);
        (new Filesystem())->remove($kernel->getCacheDir());
        $kernel->boot();
        try {
            $container = $kernel->getContainer();
            $tags      = $container->getParameter('test.timer_handler.tags');
            self::assertIsArray($tags);
            if (class_exists(AsMessageHandler::class)) {
                self::assertTrue($container->getParameter('test.timer_handler.autoconfigured'));
                self::assertContains('messenger.message_handler', $tags);
            } else {
                self::assertFalse($container->getParameter('test.timer_handler.autoconfigured'));
                self::assertNotContains('messenger.message_handler', $tags);
            }
        } finally {
            $kernel->shutdown();
        }
    }
}
