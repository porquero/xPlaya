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
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Provisions a new entity - an empty table with system columns only,
 * verified against information_schema before it is offered anywhere.
 * No UI exists yet, so this is the only door - same
 * reasoning as CreateApiCredentialCommand. Fields are added
 * afterward, one at a time, with xplaya:schema:add-field.
 *
 * --own-scope/--team-scope son ahora VALUE_NEGATABLE: por defecto `true`
 * (igual que createEntity()), y `--no-own-scope`/`--no-team-scope` es el
 * opt-out explícito para una entidad auxiliar/técnica que de verdad no
 * necesita dueño ni equipo.
 */
#[AsCommand(
    name: 'xplaya:schema:create-entity',
    description: 'Creates a new entity: an empty table with system columns only',
)]
final class CreateEntityCommand extends Command
{
    public function __construct(private readonly SchemaSynchronizer $synchronizer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Logical entity name, e.g. "Vendor"')
            ->addArgument('table', InputArgument::REQUIRED, 'Logical table name, unprefixed, e.g. "vendor"')
            ->addOption('own-scope', null, InputOption::VALUE_NEGATABLE, 'Adds assignedUserId and enables the ACL "own" scope', true)
            ->addOption('team-scope', null, InputOption::VALUE_NEGATABLE, 'Enables the ACL "team" scope (entity_team)', true)
            ->addOption('editable-by-default', null, InputOption::VALUE_NONE, 'Makes the list view go straight to Edit instead of the read-only detail view')
            ->addOption('label', null, InputOption::VALUE_REQUIRED, 'Display label seeded into xplaya_label as the base labelKey (defaults to the humanize() fallback when omitted)')
            ->addOption('label-plural', null, InputOption::VALUE_REQUIRED, 'Plural display label seeded into xplaya_label as "EntityName.plural" (omitted entirely when not given)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $name = (string) $input->getArgument('name');
        $table = (string) $input->getArgument('table');

        try {
            $this->synchronizer->createEntity(
                $name,
                $table,
                supportsOwnScope: (bool) $input->getOption('own-scope'),
                supportsTeamScope: (bool) $input->getOption('team-scope'),
                editableByDefault: (bool) $input->getOption('editable-by-default'),
                label: $input->getOption('label'),
                labelPlural: $input->getOption('label-plural'),
            );
        } catch (\LogicException|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Entity "%s" created (table "%s"), verified against information_schema.',
            $name,
            $table,
        ));

        return Command::SUCCESS;
    }
}
