<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Timer;

use DateTimeImmutable;

/**
 * One stored timer, as {@see WorkflowTimerStore} reads it (since 2.5). Dates are UTC.
 *
 * @internal
 */
final readonly class WorkflowTimerRow
{
    public function __construct(
        public int $id,
        public string $tenantKey,
        public string $workflowSlug,
        public string $subjectClass,
        public string $subjectRef,
        public string $transition,
        public DateTimeImmutable $enteredAt,
        public DateTimeImmutable $dueAt,
        public int $attempts,
    ) {
    }
}
