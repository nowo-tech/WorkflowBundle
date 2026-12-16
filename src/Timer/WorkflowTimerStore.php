<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Timer;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Nowo\WorkflowBundle\Entity\WorkflowTimer;
use Nowo\WorkflowBundle\Model\WorkflowSubjectRef;
use Nowo\WorkflowBundle\Model\WorkflowTenant;
use Nowo\WorkflowBundle\Repository\WorkflowDefinitionRepository;
use Nowo\WorkflowBundle\Tenancy\SubjectPinStore;
use Throwable;

use function is_numeric;
use function is_string;

/**
 * Reads and writes the pending timers of subjects (since 2.5, table `workflow_timer`) with plain DBAL statements on the
 * connection of the definitions, like {@see SubjectPinStore}: a write never flushes a
 * unit of work; inside a transaction it is part of it (a savepoint inside the application's), outside one it commits on
 * its own. Every date is stored and compared in UTC.
 *
 * Firing a timer once with several workers or replicas: {@see claim()} is a single conditional UPDATE (`WHERE id = ?
 * AND (lease_until IS NULL OR lease_until < now)`), so exactly one runner gets a row until its lease ends.
 *
 * Stateless (table and column names are read from the mapping per call, table prefix included).
 *
 * @internal
 */
final readonly class WorkflowTimerStore
{
    private const SAVEPOINT = 'nowo_workflow_timer';

    public function __construct(
        private WorkflowDefinitionRepository $repository,
    ) {
    }

    /**
     * The current time in UTC (the zone every timer date is stored and compared in).
     */
    public static function utc(DateTimeImmutable $time): DateTimeImmutable
    {
        return $time->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * The timers of a subject in one workflow, re-checked byte for byte (a case-insensitive collation only pre-filters).
     *
     * @return list<WorkflowTimerRow>
     */
    public function forSubject(string $tenantKey, string $workflowSlug, string $subjectRef): array
    {
        $m  = $this->metadata();
        $qb = $this->select()
            ->where($m['tenant'] . ' = :tenant')
            ->andWhere($m['slug'] . ' = :slug')
            ->andWhere($m['ref'] . ' = :ref')
            ->orderBy($m['id'])
            ->setParameter('tenant', $tenantKey)
            ->setParameter('slug', $workflowSlug)
            ->setParameter('ref', $subjectRef);

        $rows = [];
        foreach ($this->rows($qb->executeQuery()->fetchAllAssociative()) as $row) {
            if ($row->tenantKey === $tenantKey && $row->workflowSlug === $workflowSlug && $row->subjectRef === $subjectRef) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Up to $limit timers due at $now and not leased by a runner, the most overdue first. A timer given back (after a
     * conflict or an error) ranks by its retry time, not by its original due time: failing timers queue behind the
     * timers that became due before their retry, so they never fill a batch ahead of healthy ones.
     *
     * @return list<WorkflowTimerRow>
     */
    public function due(DateTimeImmutable $now, int $limit): array
    {
        $m   = $this->metadata();
        $now = self::utc($now);
        $qb  = $this->select()
            ->where($m['due'] . ' <= :now')
            ->andWhere('(' . $m['lease_until'] . ' IS NULL OR ' . $m['lease_until'] . ' < :now)')
            // lease_until is null (never tried) or later than due_at (a claim or a release happens after it was due).
            ->orderBy('COALESCE(' . $m['lease_until'] . ', ' . $m['due'] . ')')
            ->addOrderBy($m['id'])
            ->setMaxResults($limit)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE);

        return $this->rows($qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * Starts (or restarts) the timer of a subject's transition: the row of that tenant, workflow, subject and
     * transition is replaced. A concurrent writer of the same row wins (its dates are as recent).
     */
    public function put(string $tenantKey, string $workflowSlug, string $subjectClass, string $subjectRef, string $transition, DateTimeImmutable $enteredAt, DateTimeImmutable $dueAt): void
    {
        $this->inSavepoint(function () use ($tenantKey, $workflowSlug, $subjectClass, $subjectRef, $transition, $enteredAt, $dueAt): void {
            $this->remove($tenantKey, $workflowSlug, $subjectRef, $transition);
            $m = $this->metadata();
            $this->repository->connection()->insert($m['table'], [
                $m['tenant']     => $tenantKey,
                $m['slug']       => $workflowSlug,
                $m['class']      => $subjectClass,
                $m['ref']        => $subjectRef,
                $m['transition'] => $transition,
                $m['entered']    => self::utc($enteredAt),
                $m['due']        => self::utc($dueAt),
                $m['attempts']   => 0,
            ], [
                $m['tenant']     => Types::STRING,
                $m['slug']       => Types::STRING,
                $m['class']      => Types::STRING,
                $m['ref']        => Types::STRING,
                $m['transition'] => Types::STRING,
                $m['entered']    => Types::DATETIME_IMMUTABLE,
                $m['due']        => Types::DATETIME_IMMUTABLE,
                $m['attempts']   => Types::INTEGER,
            ]);
        });
    }

    /**
     * Removes the timer of a subject's transition; returns how many rows went.
     */
    public function remove(string $tenantKey, string $workflowSlug, string $subjectRef, string $transition): int
    {
        $removed = 0;
        foreach ($this->forSubject($tenantKey, $workflowSlug, $subjectRef) as $row) {
            if ($row->transition === $transition) {
                $removed += $this->deleteById($row->id);
            }
        }

        return $removed;
    }

    /**
     * Leases a due row to $owner until $until; false when another runner holds it (or it is gone).
     */
    public function claim(int $id, string $owner, DateTimeImmutable $now, DateTimeImmutable $until): bool
    {
        $m = $this->metadata();

        return $this->repository->connection()->executeStatement(
            'UPDATE ' . $m['table'] . ' SET ' . $m['lease_owner'] . ' = ?, ' . $m['lease_until'] . ' = ?, ' . $m['attempts'] . ' = ' . $m['attempts'] . ' + 1'
            . ' WHERE ' . $m['id'] . ' = ? AND (' . $m['lease_until'] . ' IS NULL OR ' . $m['lease_until'] . ' < ?)',
            [$owner, self::utc($until), $id, self::utc($now)],
            [Types::STRING, Types::DATETIME_IMMUTABLE, Types::INTEGER, Types::DATETIME_IMMUTABLE],
        ) === 1;
    }

    /**
     * Gives a leased row back, to be tried again from $retryAt on (after a conflict or a failure).
     */
    public function release(int $id, string $owner, DateTimeImmutable $retryAt): void
    {
        $m = $this->metadata();
        $this->repository->connection()->executeStatement(
            'UPDATE ' . $m['table'] . ' SET ' . $m['lease_owner'] . ' = NULL, ' . $m['lease_until'] . ' = ? WHERE ' . $m['id'] . ' = ? AND ' . $m['lease_owner'] . ' = ?',
            [self::utc($retryAt), $id, $owner],
            [Types::DATETIME_IMMUTABLE, Types::INTEGER, Types::STRING],
        );
    }

    /**
     * Removes a row this runner leased (fired, stale or skipped); 0 when it is gone or was replaced meanwhile.
     */
    public function deleteClaimed(int $id, string $owner): int
    {
        $m = $this->metadata();

        return (int) $this->repository->connection()->executeStatement(
            'DELETE FROM ' . $m['table'] . ' WHERE ' . $m['id'] . ' = ? AND ' . $m['lease_owner'] . ' = ?',
            [$id, $owner],
            [Types::INTEGER, Types::STRING],
        );
    }

    /**
     * Removes every timer of a subject (all workflows) of exactly that tenant key and reference, e.g. when the host
     * deletes or anonymises it.
     *
     * @return int timers removed
     */
    public function forget(WorkflowSubjectRef $subject, ?WorkflowTenant $tenant): int
    {
        $m   = $this->metadata();
        $key = WorkflowTenant::storageKey($tenant);
        $qb  = $this->select()
            ->where($m['tenant'] . ' = :tenant')
            ->andWhere($m['ref'] . ' = :ref')
            ->setParameter('tenant', $key)
            ->setParameter('ref', $subject->id);

        $removed = 0;
        foreach ($this->rows($qb->executeQuery()->fetchAllAssociative()) as $row) {
            if ($row->tenantKey === $key && $row->subjectRef === $subject->id) {
                $removed += $this->deleteById($row->id);
            }
        }

        return $removed;
    }

    /**
     * How many timers are stored (pending, leased or not).
     */
    public function count(): int
    {
        $m = $this->metadata();

        return (int) $this->repository->connection()->fetchOne('SELECT COUNT(*) FROM ' . $m['table']);
    }

    private function deleteById(int $id): int
    {
        $m = $this->metadata();

        return (int) $this->repository->connection()->executeStatement('DELETE FROM ' . $m['table'] . ' WHERE ' . $m['id'] . ' = ?', [$id], [Types::INTEGER]);
    }

    /**
     * Runs a write in a savepoint of the open transaction (so a unique violation never aborts the application's
     * transaction, PostgreSQL), or on its own outside one. A unique violation means a concurrent writer won: ignored.
     *
     * @param callable(): void $write
     */
    private function inSavepoint(callable $write): void
    {
        $connection = $this->repository->connection();
        $savepoint  = $connection->isTransactionActive() && $connection->getDatabasePlatform()->supportsSavepoints();
        if ($savepoint) {
            $connection->createSavepoint(self::SAVEPOINT);
        }
        try {
            $write();
            if ($savepoint) {
                $connection->releaseSavepoint(self::SAVEPOINT);
            }
        } catch (Throwable $exception) {
            if ($savepoint) {
                $connection->rollbackSavepoint(self::SAVEPOINT);
            }
            if (!$exception instanceof UniqueConstraintViolationException) {
                throw $exception;
            }
        }
    }

    private function select(): QueryBuilder
    {
        $m = $this->metadata();

        return $this->repository->connection()->createQueryBuilder()
            ->select(
                $m['id'] . ' AS timer_id',
                $m['tenant'] . ' AS timer_tenant',
                $m['slug'] . ' AS timer_slug',
                $m['class'] . ' AS timer_class',
                $m['ref'] . ' AS timer_ref',
                $m['transition'] . ' AS timer_transition',
                $m['entered'] . ' AS timer_entered',
                $m['due'] . ' AS timer_due',
                $m['attempts'] . ' AS timer_attempts',
            )
            ->from($m['table']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<WorkflowTimerRow>
     */
    private function rows(array $rows): array
    {
        $timers = [];
        $utc    = new DateTimeZone('UTC');
        foreach ($rows as $row) {
            if (!is_numeric($row['timer_id']) || !is_string($row['timer_tenant']) || !is_string($row['timer_slug']) || !is_string($row['timer_class'])
                || !is_string($row['timer_ref']) || !is_string($row['timer_transition']) || !is_string($row['timer_entered']) || !is_string($row['timer_due'])) {
                continue;
            }
            $timers[] = new WorkflowTimerRow(
                (int) $row['timer_id'],
                $row['timer_tenant'],
                $row['timer_slug'],
                $row['timer_class'],
                $row['timer_ref'],
                $row['timer_transition'],
                new DateTimeImmutable($row['timer_entered'], $utc),
                new DateTimeImmutable($row['timer_due'], $utc),
                is_numeric($row['timer_attempts']) ? (int) $row['timer_attempts'] : 0,
            );
        }

        return $timers;
    }

    /**
     * @return array{table: string, id: string, tenant: string, slug: string, class: string, ref: string, transition: string, entered: string, due: string, lease_owner: string, lease_until: string, attempts: string}
     */
    private function metadata(): array
    {
        $metadata = $this->repository->bundleMetadata(WorkflowTimer::class);
        $platform = $this->repository->connection()->getDatabasePlatform();
        $quote    = static fn (string $field): string => $platform->quoteSingleIdentifier($metadata->getColumnName($field));

        return [
            'table'       => $metadata->getTableName(),
            'id'          => $quote('id'),
            'tenant'      => $quote('tenantKey'),
            'slug'        => $quote('workflowSlug'),
            'class'       => $quote('subjectClass'),
            'ref'         => $quote('subjectRef'),
            'transition'  => $quote('transitionName'),
            'entered'     => $quote('enteredAt'),
            'due'         => $quote('dueAt'),
            'lease_owner' => $quote('leaseOwner'),
            'lease_until' => $quote('leaseUntil'),
            'attempts'    => $quote('attempts'),
        ];
    }
}
