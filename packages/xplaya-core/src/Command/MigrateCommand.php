<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Migration\MigrationFailedException;
use Xplaya\Core\Admin\MigrationRunner;

/**
 * Applies the pending .sql files of database/migraciones/ to this instance.
 * Meant for the deploy script (with --no-interaction) or to run by hand.
 */
#[AsCommand(
    name: 'xplaya:migrate',
    description: 'Aplica las migraciones .sql pendientes de esta instancia (--status las lista sin ejecutar; --baseline marca como aplicadas las que la base ya tiene)',
)]
final class MigrateCommand extends Command
{
    public function __construct(
        private readonly MigrationRunner $runner,
        private readonly string $defaultDirectory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Carpeta con los .sql', $this->defaultDirectory)
            ->addOption('status', null, InputOption::VALUE_NONE, 'Solo muestra qué falta, sin ejecutar nada')
            ->addOption(
                'baseline',
                null,
                InputOption::VALUE_OPTIONAL,
                'Marca como aplicadas, SIN ejecutarlas, todas las migraciones (o hasta el archivo indicado, inclusive)',
                false,
            )
            ->addOption('force', null, InputOption::VALUE_NONE, 'Con --baseline: marca las migraciones aunque la base no tenga todo lo que crean');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dir = (string) $input->getOption('dir');

        try {
            if ($input->hasParameterOption('--baseline')) {
                return $this->baseline($io, $dir, $input->getOption('baseline'), (bool) $input->getOption('force'));
            }

            $state = $this->runner->status($dir);
            $this->report($io, $state);

            if ($state['changed'] !== []) {
                $io->error('Hay migraciones aplicadas cuyo archivo cambió: no se ejecuta nada.');

                return Command::FAILURE;
            }
            if ($state['pending'] === []) {
                $io->success('La base está al día.');

                return Command::SUCCESS;
            }
            if ($input->getOption('status')) {
                return Command::SUCCESS;
            }

            // A real run is a one-way street: ask for the backup unless a script
            // (--no-interaction) is already taking responsibility for it.
            if ($input->isInteractive()) {
                // Making the backup first can take minutes.
                $this->runner->allowLongIdle();
                if (!$io->confirm('MariaDB no deshace cambios de esquema. ¿Hiciste un respaldo de la base?', false)) {
                    $io->warning('Cancelado. Haz el respaldo y vuelve a correr el comando.');

                    return Command::FAILURE;
                }
            }

            $ran = $this->runner->migrate($dir, static function (string $name) use ($io): void {
                $io->writeln('  → ' . $name);
            });
            $io->success(sprintf('Migraciones aplicadas: %d', count($ran)));

            return Command::SUCCESS;
        } catch (MigrationFailedException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    private function baseline(SymfonyStyle $io, string $dir, mixed $option, bool $force): int
    {
        $upTo = is_string($option) && $option !== '' ? $option : null;
        $marked = $this->runner->baseline($dir, $upTo, $force);
        $io->success(sprintf('Marcadas como aplicadas, sin ejecutarlas: %d', count($marked)));

        return Command::SUCCESS;
    }

    /** @param array{pending: list<\Xplaya\Core\Access\Migration\MigrationFile>, applied: int, changed: list<string>, missing: list<string>} $state */
    private function report(SymfonyStyle $io, array $state): void
    {
        $io->writeln(sprintf('Aplicadas: %d · Pendientes: %d', $state['applied'], count($state['pending'])));
        foreach ($state['pending'] as $file) {
            $io->writeln('  pendiente  ' . $file->name);
        }
        foreach ($state['changed'] as $name) {
            $io->writeln('  <error>cambió</error>     ' . $name);
        }
        foreach ($state['missing'] as $name) {
            $io->writeln('  <comment>sin archivo</comment> ' . $name);
        }
    }
}
