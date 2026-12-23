<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Admin\ChannelPrivacyAdministrator;

/** Empties old events and conversations of the Meta channels. Records are kept. For a daily cron. */
#[AsCommand(name: 'xplaya:channel:purge', description: 'Vacía eventos y conversaciones antiguas de los canales de Meta')]
final class PurgeChannelDataCommand extends Command
{
    public function __construct(private readonly ChannelPrivacyAdministrator $privacy)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Días de antigüedad a partir de los cuales se vacía', (string) ChannelPrivacyAdministrator::RETENTION_DAYS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = (string) $input->getOption('days');
        if (!ctype_digit($days) || (int) $days < 1) {
            $io->error('--days debe ser un entero de 1 o más.');

            return Command::INVALID;
        }

        $io->writeln(sprintf('Elementos vaciados: %d', $this->privacy->purge((int) $days)));

        return Command::SUCCESS;
    }
}
