<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Xplaya\Core\Access\Exception\AiUnavailableException;
use Xplaya\Core\Admin\SetupIa\PlanGeneratorInterface;

/**
 * Asks the AI for a plan. The plan goes to the output as JSON; nothing is
 * changed. Exit code 2 means it still has problems to fix by hand.
 */
#[AsCommand(name: 'xplaya:setup-ia:generate', description: 'Genera un plan de Setup IA a partir de un archivo con la instrucción')]
final class SetupIaGenerateCommand extends Command
{
    public function __construct(private readonly PlanGeneratorInterface $generator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('instruction', InputArgument::REQUIRED, 'Archivo de texto con lo que necesita la persona');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $text = @file_get_contents((string) $input->getArgument('instruction'));
        if ($text === false) {
            $errors->writeln('No se pudo leer el archivo de la instrucción.');

            return Command::FAILURE;
        }

        try {
            $result = $this->generator->generate($text);
        } catch (\InvalidArgumentException|AiUnavailableException $e) {
            $errors->writeln($e->getMessage());

            return Command::FAILURE;
        }

        $output->writeln($result->planText, OutputInterface::OUTPUT_RAW);

        return $result->isValid() ? Command::SUCCESS : Command::INVALID;
    }
}
