<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Contract\NotificationGatewayInterface;
use Xplaya\Core\Access\Notification\EmailDispatcher;

/**
 * Sends the e-mails of the notices that asked for one, retrying the ones that
 * failed, and clears read notices older than the retention. For the server's
 * cron, once a minute, next to the connector dispatcher.
 */
#[AsCommand(
    name: 'xplaya:notification:send',
    description: 'Envía los correos de los avisos pendientes y limpia los avisos leídos antiguos (para el cron, una vez por minuto)',
)]
final class SendNotificationEmailsCommand extends Command
{
    public function __construct(
        private readonly EmailDispatcher $dispatcher,
        private readonly NotificationGatewayInterface $notices,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('keep-days', null, InputOption::VALUE_REQUIRED, 'Días que se conserva un aviso ya leído', '90');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $report = $this->dispatcher->dispatch();
        $purged = $this->notices->purgeRead(max(1, (int) $input->getOption('keep-days')));

        $io->writeln(sprintf('Correos enviados: %d, para reintentar: %d, descartados: %d, avisos antiguos retirados: %d', $report['sent'], $report['retry'], $report['dead'], $purged));

        return Command::SUCCESS;
    }
}
