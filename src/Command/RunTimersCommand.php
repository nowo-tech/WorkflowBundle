<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Command;

use Nowo\WorkflowBundle\Contract\WorkflowTimersInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function is_numeric;
use function sprintf;

/**
 * Fires the due timed transitions (nowo:workflow:timers:run, since 2.5): run it every few minutes from cron or the
 * Symfony Scheduler, on as many workers or replicas as you like (each timer fires once). Exit code 1 when a timer
 * failed (it is retried on a later run) or when timers are not enabled.
 */
#[AsCommand(
    name: 'nowo:workflow:timers:run',
    description: 'Apply the timed workflow transitions that are due',
)]
final class RunTimersCommand extends Command
{
    public function __construct(
        private readonly ?WorkflowTimersInterface $timers = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Most timers handled by this run (at most timers.batch_size)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->timers instanceof WorkflowTimersInterface) {
            $io->error('Timed transitions are not enabled (nowo_workflow.timers.enabled).');

            return Command::FAILURE;
        }
        $limit  = $input->getOption('limit');
        $result = $this->timers->runDue(is_numeric($limit) ? (int) $limit : null);

        $io->writeln(sprintf('Fired: %d, skipped: %d, conflicts: %d, failed: %d, held by another runner: %d.', $result->fired, $result->skippedTotal(), $result->conflicts, $result->failed, $result->contended));
        foreach ($result->skipped as $reason => $count) {
            $io->writeln(sprintf('  skipped (%s): %d', $reason, $count));
        }

        return $result->failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
