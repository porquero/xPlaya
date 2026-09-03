<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * There is no UI, so this is how an administrator sees whether a field
 * type change (docs/10 §8) is still backfilling, finished, or failed -
 * and, on failure, the exact error that xplaya_schema_job recorded.
 */
#[AsCommand(
    name: 'xplaya:schema:job-status',
    description: 'Shows the status of a schema job (docs/10 §8)',
)]
final class SchemaJobStatusCommand extends Command
{
    public function __construct(private readonly SchemaSynchronizer $synchronizer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('job', InputArgument::REQUIRED, 'The job id returned by xplaya:schema:change-field-type');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $job = $this->synchronizer->jobStatus((string) $input->getArgument('job'));
        } catch (\LogicException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->table(['status', 'rows processed', 'rows total', 'last processed id', 'error'], [[
            $job->getStatus(),
            (string) $job->rowsProcessed,
            $job->rowsTotal !== null ? (string) $job->rowsTotal : 'n/a',
            $job->lastProcessedId ?? 'n/a',
            $job->errorMessage ?? '',
        ]]);

        return Command::SUCCESS;
    }
}
