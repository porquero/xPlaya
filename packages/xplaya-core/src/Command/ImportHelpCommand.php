<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Help\InvalidHelpException;
use Xplaya\Core\Admin\Help\HelpImporter;
use Xplaya\Core\Admin\Help\HelpImportReport;

/**
 * Loads a seed file of help entries. The whole file is checked first and
 * nothing is written unless every entry is sound; with --dry-run it says what
 * it would do and writes nothing.
 */
#[AsCommand(
    name: 'xplaya:help:import',
    description: 'Importa ayudas contextuales desde un archivo YAML (todo o nada)',
)]
final class ImportHelpCommand extends Command
{
    public function __construct(private readonly HelpImporter $importer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Archivo YAML con la lista de ayudas')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Muestra lo que haría sin escribir nada')
            ->addOption('overwrite', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Clave de una ayuda que se reemplaza aunque tenga ediciones locales (repetible)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = (string) $input->getArgument('file');

        if (!is_file($path) || !is_readable($path)) {
            $io->error(sprintf('No se puede leer el archivo "%s".', $path));

            return Command::FAILURE;
        }

        /** @var list<string> $overwrite */
        $overwrite = array_values(array_map('strval', (array) $input->getOption('overwrite')));
        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $report = $this->importer->import((string) file_get_contents($path), $dryRun, $overwrite);
        } catch (InvalidHelpException $e) {
            $io->error('El archivo no se importó: nada se escribió.');
            $io->listing($e->issues);

            return Command::FAILURE;
        }

        foreach ($report->items() as $item) {
            $io->writeln(sprintf('  <info>%s</info>  [%s] %s', $item['key'], $item['status'], $item['message']));
        }
        foreach ($report->notInFile() as $description) {
            $io->writeln(sprintf('  <comment>%s</comment>  está en la base y no en el archivo; se conservó.', $description));
        }

        $io->newLine();
        $io->success(sprintf(
            '%screadas: %d · actualizadas: %d · conservadas: %d · sin cambios: %d · errores: 0',
            $dryRun ? '[dry-run, no se escribió nada] ' : '',
            $report->count(HelpImportReport::CREATED),
            $report->count(HelpImportReport::UPDATED),
            $report->count(HelpImportReport::KEPT),
            $report->count(HelpImportReport::UNCHANGED),
        ));

        return Command::SUCCESS;
    }
}
