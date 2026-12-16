<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Collation;

use Nowo\MigrationsKitContracts\Collation\ExactKeyColumn;
use Nowo\MigrationsKitContracts\Collation\ExactKeyColumnsInterface;
use Nowo\WorkflowBundle\Doctrine\BinaryKeyCollationSubscriber;
use Nowo\WorkflowBundle\Doctrine\TableNamePrefixer;

/**
 * Declares the key columns of the bundle tables as identity keys (REQ-SEC-006).
 *
 * These are the columns {@see BinaryKeyCollationSubscriber} gives a binary NO PAD
 * collation when the schema is generated. The declaration is what makes that verifiable against a real database:
 * nowo:migrations:check-key-collations fails when one of them is not binary NO PAD, including the case the listener
 * cannot cover — a table created before 1.15.2, converted by hand, or a column added later and never collated.
 *
 * Table names come from {@see TableNamePrefixer}, never from a literal: a host that sets nowo_workflow.table_prefix
 * has `acme_definition`, not `workflow_definition`, and a literal would report a false failure on exactly those
 * hosts. The declaration follows the same prefix the mapping does.
 *
 * Registered only when MigrationsKitBundle is installed (optional dependency); it adds nothing at runtime otherwise.
 */
final readonly class WorkflowExactKeyColumns implements ExactKeyColumnsInterface
{
    public const OWNER = 'nowo-tech/workflow-bundle';

    /** @var array<string, array<string, string>> unprefixed table => column => what the key is */
    private const COLUMNS = [
        'workflow_definition' => [
            'tenant_key' => 'tenant key: selects the definitions of one tenant, part of a unique index',
            'slug'       => 'definition slug: the key a host looks a workflow up by',
        ],
        'workflow_subject_pin' => [
            'tenant_key'    => 'tenant key of the pinned subject',
            'workflow_slug' => 'definition slug the subject is pinned to',
            'subject_ref'   => 'host subject reference: an id supplied by the host, compared with =',
        ],
        // Since 2.2.
        'workflow_definition_sequence' => [
            'tenant_key' => 'tenant key of the version counter, part of its primary key',
            'slug'       => 'definition slug of the version counter, part of its primary key',
        ],
        // Since 2.5.
        'workflow_timer' => [
            'tenant_key'      => 'tenant key of the subject of the timer',
            'workflow_slug'   => 'definition slug of the timer',
            'subject_ref'     => 'host subject reference: an id supplied by the host, compared with =',
            'transition_name' => 'timed transition name, part of the unique index',
        ],
    ];

    public function __construct(private TableNamePrefixer $prefixer)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function exactKeyColumns(): array
    {
        $columns = [];
        foreach (self::COLUMNS as $table => $declared) {
            foreach ($declared as $column => $purpose) {
                $columns[] = new ExactKeyColumn($this->prefixer->applyPrefix($table), $column, self::OWNER, $purpose);
            }
        }

        return $columns;
    }
}
