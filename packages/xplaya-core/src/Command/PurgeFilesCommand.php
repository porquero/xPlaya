<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Contract\FileGatewayInterface;
use Xplaya\Core\Access\Contract\FileStorageInterface;

/**
 * Removes from the storage the files nobody can reach any more: those
 * replaced or cleared in a record, and those uploaded but never saved with a
 * record. Waits a number of days so a mistake can still be undone by hand.
 */
#[AsCommand(
    name: 'xplaya:files:purge',
    description: 'Borra del almacenamiento los archivos reemplazados o que nunca se asociaron a un registro',
)]
final class PurgeFilesCommand extends Command
{
    public function __construct(
        private readonly FileGatewayInterface $files,
        private readonly FileStorageInterface $storage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Días de espera antes de borrar', '7');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = max(1, (int) $input->getOption('days'));

        $removed = 0;
        foreach ($this->files->findPurgeable($days * 86400) as $file) {
            try {
                $this->storage->delete($file['storageKey']);
            } catch (\Throwable $e) {
                $io->warning(sprintf('No se pudo borrar %s: %s', $file['id'], $e->getMessage()));
                continue;
            }
            $this->files->remove($file['id']);
            ++$removed;
        }

        $io->success(sprintf('%d archivo(s) borrado(s).', $removed));

        return Command::SUCCESS;
    }
}
