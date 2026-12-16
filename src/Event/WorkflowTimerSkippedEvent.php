<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Event;

use DateTimeImmutable;

/**
 * A due timer was dropped without applying its transition (since 2.5): ids only, no entity. Forward it to an audit log.
 *
 * Reasons: {@see self::REASON_STALE} (the subject left the source place, or the version it runs has no such timer any
 * more), {@see self::REASON_BLOCKED} (a guard blocked the transition when it was due), {@see self::REASON_NOT_FOUND}
 * (the subject loader found no subject) and {@see self::REASON_OVERDUE} (due longer ago than
 * `timers.max_overdue_hours`, e.g. after a downtime). Dispatched by the runner when no transaction is open.
 */
final readonly class WorkflowTimerSkippedEvent
{
    public const REASON_STALE = 'stale';

    public const REASON_BLOCKED = 'blocked';

    public const REASON_NOT_FOUND = 'not_found';

    public const REASON_OVERDUE = 'overdue';

    /**
     * @param string|null $tenant subject's tenant key (null for a subject without a tenant)
     * @param DateTimeImmutable $dueAt when the transition was due (UTC)
     */
    public function __construct(
        public string $workflowSlug,
        public string $transition,
        public string $subjectClass,
        public string $subjectRef,
        public ?string $tenant,
        public string $reason,
        public DateTimeImmutable $dueAt,
        public DateTimeImmutable $occurredAt,
    ) {
    }
}
