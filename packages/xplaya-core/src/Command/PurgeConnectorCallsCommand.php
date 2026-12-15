<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Admin\OutboundCallAdministrator;

/**
 * Empties the body and the answer of calls to external systems that finished
 * long ago, since they can carry personal data. The line of each call stays.
 * Meant for a daily cron.
 */
#[AsCommand(
    name: 'xplaya:connector:purge',
    description: 'Vacía el contenido de las llamadas a sistemas externos ya terminadas hace más de N días (para el cron, una vez al día)',
)]
final class PurgeConnectorCallsCommand extends Command
{
    public function __construct(private readonly OutboundCallAdministrator $calls)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Días de antigüedad a partir de los cuales se vacía el contenido', (string) OutboundCallAdministrator::DEFAULT_RETENTION_DAYS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = (string) $input->getOption('days');
        if (!ctype_digit($days) || (int) $days < 1) {
            $io->error('--days debe ser un entero de 1 o más.');

            return Command::INVALID;
        }

        $io->writeln(sprintf('Llamadas vaciadas: %d', $this->calls->purge((int) $days)));

        return Command::SUCCESS;
    }
}
