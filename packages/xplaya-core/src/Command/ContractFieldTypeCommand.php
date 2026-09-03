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
 * The deliberate, separate "contract" step of a field type change
 * (docs/10 §4, docs/10 §8): retires the old field once its replacement's
 * backfill has reached "applied". Never automatic - an administrator has
 * to run this on purpose, after checking the new field looks right.
 */
#[AsCommand(
    name: 'xplaya:schema:contract-field-type',
    description: 'Retires the old field of a completed type change (deprecates it - data and column stay)',
)]
final class ContractFieldTypeCommand extends Command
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
            $this->synchronizer->contractFieldTypeChange((string) $input->getArgument('job'));
        } catch (\LogicException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success('Old field deprecated. Its column and data stay; it is no longer served.');

        return Command::SUCCESS;
    }
}
