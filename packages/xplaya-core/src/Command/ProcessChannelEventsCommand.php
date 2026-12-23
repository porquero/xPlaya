<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Channel\ChannelEventProcessor;

/**
 * Processes the events Meta sent that are still pending or due for a retry.
 * For the cron, once a minute: two overlapping runs never take the same event.
 */
#[AsCommand(
    name: 'xplaya:channel:process',
    description: 'Procesa los eventos de los canales de Meta que están en cola (para el cron, una vez por minuto)',
)]
final class ProcessChannelEventsCommand extends Command
{
    public function __construct(private readonly ChannelEventProcessor $processor)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $report = $this->processor->processDue();

        $io->writeln(sprintf('Procesados: %d, para reintentar: %d, descartados: %d', $report['done'], $report['retried'], $report['dead']));

        return Command::SUCCESS;
    }
}
