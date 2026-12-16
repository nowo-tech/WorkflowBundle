<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Enum;

/**
 * Unit of the delay of a timed transition (since 2.5). Delays are counted in UTC from the moment the subject entered
 * the transition's source place: a day is 24 hours (no daylight-saving shift).
 */
enum WorkflowTimerUnit: string
{
    case Hours = 'hours';

    case Days = 'days';

    /** Longest delay: 10 years. */
    public const MAX_SECONDS = 315360000;

    public function seconds(): int
    {
        return match ($this) {
            self::Hours => 3600,
            self::Days  => 86400,
        };
    }

    /**
     * The largest delay of this unit (10 years).
     */
    public function maxDelay(): int
    {
        return intdiv(self::MAX_SECONDS, $this->seconds());
    }
}
