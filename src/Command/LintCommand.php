<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Command;

use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Nowo\WorkflowBundle\Repository\WorkflowDefinitionRepository;
use Nowo\WorkflowBundle\Service\WorkflowShapeValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_chunk;
use function count;
use function sprintf;

/**
 * Lists the stored definitions (every tenant and version) whose transitions FrameworkBundle would refuse
 * (nowo:workflow:lint, since 1.15.2): a transition without source or target place, or a state machine transition with
 * several target places. 1.15.x still runs them (with a deprecation); 1.16.0 refuses to build them. Since 2.5 also a
 * timer out of range or on an automatic transition, and metadata that does not fit the schema. Exit code 1 when one is
 * found.
 */
#[AsCommand(
    name: 'nowo:workflow:lint',
    description: 'List stored workflow definitions with transitions FrameworkBundle would refuse',
)]
final class LintCommand extends Command
{
    /** Definitions loaded at a time. */
    public const BATCH = 50;

    /**
     * @param WorkflowMetadataSchema|null $metadataSchema since 2.5: metadata that does not fit the schema is listed too
     */
    public function __construct(
        private readonly WorkflowDefinitionRepository $repository,
        private readonly ?WorkflowMetadataSchema $metadataSchema = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $rows = [];
        $ids  = $this->repository->findAllIds();
        // Bounded memory on a long history: BATCH definitions at a time, detached once checked (read-only scan).
        foreach (array_chunk($ids, self::BATCH) as $chunk) {
            /** @var list<WorkflowDefinition> $definitions */
            $definitions = $this->repository->findBy(['id' => $chunk], ['id' => 'ASC']);
            foreach ($definitions as $definition) {
                foreach ([...WorkflowShapeValidator::violations($definition), ...($this->metadataSchema?->violations($definition) ?? [])] as $violation) {
                    $rows[] = [(string) $definition->getId(), $definition->getSlug(), $definition->getTenantKey() === '' ? '(template)' : $definition->getTenantKey(), (string) $definition->getVersion(), $definition->getStatus()->value, $violation];
                }
            }
            $this->repository->release($definitions);
        }

        if ($rows === []) {
            $io->success(sprintf('%d definition(s) checked: every transition is valid.', count($ids)));

            return Command::SUCCESS;
        }

        $io->table(['id', 'slug', 'tenant', 'version', 'status', 'problem'], $rows);
        $io->error(sprintf('%d invalid transition(s). Fix them (one transition per target place on a state machine) before upgrading to 1.16.0, which refuses to build them.', count($rows)));

        return Command::FAILURE;
    }
}
