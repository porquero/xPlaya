<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Contract\ExecutedSetupPlanGatewayInterface;
use Xplaya\Core\Admin\SetupIa\PlanRun;
use Xplaya\Core\Admin\SetupIa\SetupPlanChecker;
use Xplaya\Core\Admin\SetupIa\SetupPlanExecutor;

/**
 * The console version of accepting a plan: same checks and same executor as
 * the screen. Stops at the first operation that fails.
 */
#[AsCommand(name: 'xplaya:setup-ia:run', description: 'Ejecuta un plan de Setup IA guardado en un archivo JSON')]
final class SetupIaRunCommand extends Command
{
    public function __construct(
        private readonly SetupPlanChecker $checker,
        private readonly SetupPlanExecutor $executor,
        private readonly ExecutedSetupPlanGatewayInterface $history,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('plan', InputArgument::REQUIRED, 'Archivo JSON con el plan');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $json = @file_get_contents((string) $input->getArgument('plan'));
        if ($json === false) {
            $io->error('No se pudo leer el archivo del plan.');

            return Command::FAILURE;
        }

        $check = $this->checker->check($json);
        if (!$check->isValid() || $check->plan === null) {
            $io->error(['El plan tiene errores:', ...array_map(static fn ($issue): string => $issue->message, $check->issues)]);

            return Command::FAILURE;
        }

        $run = new PlanRun($check->plan);
        while (!$run->isFinished()) {
            $run = $this->executor->step($run);
            $failure = $run->failure();
            if ($failure !== null) {
                $io->error(sprintf('Falló la operación %s después de %d hechas: %s', $failure->operationId, $run->doneCount(), $failure->message));

                return Command::FAILURE;
            }
        }

        try {
            $this->history->record(
                $run->plan->module['name'] ?? null,
                mb_substr($run->plan->summary, 0, 500),
                json_encode($run->plan->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            );
        } catch (\PDOException|\JsonException) {
        }
        $io->success(sprintf('Plan ejecutado: %d operaciones.', $run->doneCount()));

        return Command::SUCCESS;
    }
}
