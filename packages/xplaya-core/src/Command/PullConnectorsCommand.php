<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Connector\PullRunner;

/**
 * Runs the scheduled reads from external systems that are due. It goes in the
 * server's cron, once a minute: each read has its own timetable and only the
 * ones whose moment has come run, and never twice for the same moment.
 */
#[AsCommand(
    name: 'xplaya:connector:pull',
    description: 'Trae desde los sistemas externos los datos de las lecturas programadas que ya tocan (para el cron, una vez por minuto)',
)]
final class PullConnectorsCommand extends Command
{
    public function __construct(private readonly PullRunner $runner)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $reports = $this->runner->runDue(new \DateTimeImmutable());

        foreach ($reports as $r) {
            $io->writeln(sprintf(
                '%s: leídos %d, creados %d, actualizados %d, sin cambios %d, advertencias %d, errores %d%s%s',
                $r->operationId, $r->read, $r->created, $r->updated, $r->unchanged, $r->warnings, $r->errors,
                $r->truncated ? ' (quedó más por leer)' : '',
                $r->error !== null ? ' — ' . $r->error : '',
            ));
        }
        if ($reports === []) {
            $io->writeln('Nada que traer ahora.');
        }

        return Command::SUCCESS;
    }
}
