<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Automation\ScheduledRuleRunner;
use Xplaya\Core\Admin\SystemSettingsAdministrator;

/**
 * The one line the server's cron runs every minute. Runs the scheduled rules
 * that are due and leaves a heartbeat so the administration screen can tell
 * when the cron stopped.
 */
#[AsCommand(
    name: 'xplaya:automation:run-scheduled',
    description: 'Ejecuta las reglas automáticas programadas que ya les toca (para el cron, una vez por minuto)',
)]
final class RunScheduledRulesCommand extends Command
{
    public function __construct(
        private readonly ScheduledRuleRunner $runner,
        private readonly SystemSettingsAdministrator $settings,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $this->settings->recordSchedulerTick($now);
        $reports = $this->runner->runDue($now);

        foreach ($reports as $report) {
            $io->writeln(sprintf(
                '%s: %d registros revisados, %d ejecutados, %d omitidos, %d con error%s',
                $report['name'],
                $report['scanned'],
                $report['done'],
                $report['skipped'],
                $report['failed'],
                $report['truncated'] ? ' (se cortó en el máximo de registros por ejecución)' : '',
            ));
        }

        return Command::SUCCESS;
    }
}
