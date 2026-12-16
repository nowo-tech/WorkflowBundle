<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Enum;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Entity\WorkflowPlace;
use Nowo\WorkflowBundle\Entity\WorkflowTransition;
use Nowo\WorkflowBundle\Enum\WorkflowTimerUnit;
use Nowo\WorkflowBundle\Service\WorkflowShapeValidator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Since 2.5: timer delays of transitions (unit, bounds, form setters, shape checks).
 */
final class WorkflowTimerUnitTest extends TestCase
{
    #[Test]
    public function unitsAreSecondsWithATenYearCap(): void
    {
        self::assertSame(3600, WorkflowTimerUnit::Hours->seconds());
        self::assertSame(86400, WorkflowTimerUnit::Days->seconds());
        self::assertSame(87600, WorkflowTimerUnit::Hours->maxDelay());
        self::assertSame(3650, WorkflowTimerUnit::Days->maxDelay());
    }

    #[Test]
    public function theStrictSetterRefusesOutOfRangeDelays(): void
    {
        $transition = new WorkflowTransition('remind', ['sent'], ['reminded']);
        $state      = static fn (WorkflowTransition $t): array => [$t->getTimerDelay(), $t->getTimerUnit(), $t->getTimerSeconds(), $t->hasTimer()];
        self::assertSame([null, null, null, false], $state($transition));

        $transition->setTimer(3);
        self::assertSame([3, WorkflowTimerUnit::Days, 259200, true], $state($transition));
        $transition->setTimer(48, WorkflowTimerUnit::Hours);
        self::assertSame([48, WorkflowTimerUnit::Hours, 172800, true], $state($transition));
        $transition->setTimer(null);
        self::assertSame([null, null, null, false], $state($transition));
        $transition->setTimer(5, null);
        self::assertSame([null, null, null, false], $state($transition));

        foreach ([0, -1, 3651] as $delay) {
            try {
                $transition->setTimer($delay);
                self::fail('Out-of-range delay stored.');
            } catch (InvalidArgumentException) {
                self::assertSame([null, null, null, false], $state($transition));
            }
        }
    }

    #[Test]
    public function theFormSettersAreLenientAndTheShapeValidatorReports(): void
    {
        $new = static fn (): WorkflowTransition => new WorkflowTransition('remind', ['sent'], ['reminded']);
        self::assertNull($new()->setTimerUnit(WorkflowTimerUnit::Hours)->getTimerUnit(), 'A unit without a delay is ignored.');
        self::assertSame(WorkflowTimerUnit::Days, $new()->setTimerDelay(2)->getTimerUnit());
        self::assertSame(WorkflowTimerUnit::Hours, $new()->setTimerDelay(2)->setTimerUnit(WorkflowTimerUnit::Hours)->getTimerUnit());
        self::assertSame(WorkflowTimerUnit::Days, $new()->setTimerDelay(2)->setTimerUnit(WorkflowTimerUnit::Hours)->setTimerUnit(null)->getTimerUnit());
        $transition = $new()->setTimerDelay(2);
        self::assertNull(WorkflowShapeValidator::timerViolation($transition));

        $transition->setTimerDelay(0);
        self::assertSame('its timer delay must be 1 to 3650 days.', WorkflowShapeValidator::timerViolation($transition));
        $transition->setTimerDelay(5000);
        self::assertNotNull(WorkflowShapeValidator::timerViolation($transition));

        $transition->setTimerDelay(1);
        $transition->setAutomatic(true);
        self::assertSame('a timed transition cannot also be an immediate automatic transition.', WorkflowShapeValidator::timerViolation($transition));

        $definition = new WorkflowDefinition('Mail', 'mail', 'sent', 'App\\Mail');
        $definition->addPlace(new WorkflowPlace('sent'));
        $definition->addPlace(new WorkflowPlace('reminded'));
        $definition->addTransition($transition);
        self::assertSame(['Transition "remind": a timed transition cannot also be an immediate automatic transition.'], WorkflowShapeValidator::violations($definition));

        self::assertNull($transition->setTimerDelay(null)->getTimerUnit());
        self::assertNull(WorkflowShapeValidator::timerViolation($transition));
    }
}
