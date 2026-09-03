<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Starts a field type change: expand-and-contract, docs/10 §8. Creates the
 * new field and kicks off the backfill; the command returns a job id, not
 * a finished result - check it with xplaya:schema:job-status, and once it
 * reads "applied", run xplaya:schema:contract-field-type. Today the
 * backfill transport is synchronous (no worker to run), so in practice the
 * job is very often already "applied" or "failed" by the time this
 * command returns - but the command never assumes that, because that is
 * a config detail, not a guarantee.
 */
#[AsCommand(
    name: 'xplaya:schema:change-field-type',
    description: 'Changes a field\'s type via expand-and-contract (starts the backfill; does not deprecate the old field)',
)]
final class ChangeFieldTypeCommand extends Command
{
    public function __construct(private readonly SchemaSynchronizer $synchronizer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('entity', InputArgument::REQUIRED, 'Entity name, e.g. "Vendor"')
            ->addArgument('old-field', InputArgument::REQUIRED, 'Logical name of the field to replace')
            ->addArgument('new-field', InputArgument::REQUIRED, 'Logical name of the new field')
            ->addArgument('new-column', InputArgument::REQUIRED, 'Physical column name for the new field')
            ->addArgument('type', InputArgument::REQUIRED, sprintf(
                'New field type: %s',
                implode(', ', array_map(static fn (FieldType $t) => $t->value, FieldType::cases())),
            ));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $typeValue = (string) $input->getArgument('type');
        $type = FieldType::tryFrom($typeValue);
        if ($type === null) {
            $io->error(sprintf('"%s" is not a known field type.', $typeValue));

            return Command::FAILURE;
        }

        try {
            $jobId = $this->synchronizer->changeFieldType(
                (string) $input->getArgument('entity'),
                (string) $input->getArgument('old-field'),
                (string) $input->getArgument('new-field'),
                (string) $input->getArgument('new-column'),
                $type,
            );
        } catch (\LogicException|\InvalidArgumentException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('Type change started, job "%s".', $jobId));
        $io->text([
            'Check progress with:',
            sprintf('  bin/console xplaya:schema:job-status %s', $jobId),
            'Once it reads "applied", retire the old field with:',
            sprintf('  bin/console xplaya:schema:contract-field-type %s', $jobId),
        ]);

        return Command::SUCCESS;
    }
}
