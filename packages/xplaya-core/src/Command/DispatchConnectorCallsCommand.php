<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Connector\OutboundDispatcher;

/**
 * Sends the calls to external systems that the rules queued. It goes in the
 * server's cron next to the scheduled rules, once a minute: it takes only what
 * is due and what no other run has claimed, so two overlapping runs never send
 * the same call twice.
 */
#[AsCommand(
    name: 'xplaya:connector:dispatch',
    description: 'Envía las llamadas a sistemas externos que están en cola y reintenta las que fallaron (para el cron, una vez por minuto)',
)]
final class DispatchConnectorCallsCommand extends Command
{
    public function __construct(private readonly OutboundDispatcher $dispatcher)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $report = $this->dispatcher->dispatchDue();

        $io->writeln(sprintf('Enviadas: %d, para reintentar: %d, descartadas: %d', $report['sent'], $report['retried'], $report['dead']));

        return Command::SUCCESS;
    }
}
