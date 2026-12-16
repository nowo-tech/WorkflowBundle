<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Entity;

use DateTimeImmutable;
use Nowo\WorkflowBundle\Entity\WorkflowTimer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The timer entity (since 2.5) is written by the DBAL store; its getters read what the store wrote.
 */
final class WorkflowTimerTest extends TestCase
{
    #[Test]
    public function exposesItsValues(): void
    {
        $entered = new DateTimeImmutable('2026-01-05 09:00:00');
        $due     = new DateTimeImmutable('2026-01-05 21:00:00');
        $timer   = new WorkflowTimer('org-a', 'leave', 'App\\Leave', 'leave-1', 'escalate', $entered, $due);

        self::assertNull($timer->getId());
        self::assertSame(['org-a', 'leave', 'App\\Leave', 'leave-1', 'escalate'], [$timer->getTenantKey(), $timer->getWorkflowSlug(), $timer->getSubjectClass(), $timer->getSubjectRef(), $timer->getTransitionName()]);
        self::assertSame([$entered, $due], [$timer->getEnteredAt(), $timer->getDueAt()]);
        self::assertSame([null, null, 0], [$timer->getLeaseOwner(), $timer->getLeaseUntil(), $timer->getAttempts()]);
    }
}
