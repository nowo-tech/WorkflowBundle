<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Model;

use DateTimeImmutable;

/**
 * A running timer of a subject (since 2.5): the timed transition, when the subject entered its source place and when
 * the transition is due (both UTC).
 */
final readonly class WorkflowTimerView
{
    public function __construct(
        public string $workflowSlug,
        public string $transition,
        public DateTimeImmutable $enteredAt,
        public DateTimeImmutable $dueAt,
    ) {
    }
}
