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
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Adds a field to an existing entity - only when the operation classifies
 * as instant: nullable, or NOT NULL with an explicit
 * default. Anything else is rejected, not queued - there is no queue yet.
 */
#[AsCommand(
    name: 'xplaya:schema:add-field',
    description: 'Adds a field to an entity, when the operation is instant',
)]
final class AddFieldCommand extends Command
{
    public function __construct(private readonly SchemaSynchronizer $synchronizer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        // FieldType::Enum ya es soportado (B007) pero solo nace con el
        // catálogo vacío desde este comando - no hay forma de cargar
        // valores por consola todavía, solo desde /admin/schema/.../enum-values.
        $supportedTypes = array_map(
            static fn (FieldType $t) => $t->value,
            array_values(array_filter(
                FieldType::cases(),
                static fn (FieldType $t) => $t !== FieldType::Id,
            )),
        );

        $this
            ->addArgument('entity', InputArgument::REQUIRED, 'Entity name, e.g. "Vendor"')
            ->addArgument('field', InputArgument::REQUIRED, 'Logical field name, e.g. "taxId"')
            ->addArgument('column', InputArgument::REQUIRED, 'Physical column name, e.g. "tax_id"')
            ->addArgument('type', InputArgument::REQUIRED, sprintf('One of: %s', implode(', ', $supportedTypes)))
            ->addOption('not-null', null, InputOption::VALUE_NONE, 'Marks the field NOT NULL - requires --default')
            ->addOption('default', null, InputOption::VALUE_REQUIRED, 'Explicit default value, required with --not-null')
            ->addOption('personal-data', null, InputOption::VALUE_NONE, 'Flags the field as holding personal data')
            ->addOption('label', null, InputOption::VALUE_REQUIRED, 'Display label seeded into xplaya_label as "Entity.field" (defaults to the humanize() fallback when omitted)')
            ->addOption('label-plural', null, InputOption::VALUE_REQUIRED, 'Plural display label seeded into xplaya_label as "Entity.field.plural" (omitted entirely when not given)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $typeValue = (string) $input->getArgument('type');
        $type = FieldType::tryFrom($typeValue);
        if ($type === null) {
            $io->error(sprintf('Unknown field type "%s".', $typeValue));

            return Command::FAILURE;
        }

        $entity = (string) $input->getArgument('entity');
        $field = (string) $input->getArgument('field');

        try {
            $this->synchronizer->addField(
                $entity,
                $field,
                (string) $input->getArgument('column'),
                $type,
                nullable: !$input->getOption('not-null'),
                defaultValue: $input->getOption('default'),
                isPersonalData: (bool) $input->getOption('personal-data'),
                label: $input->getOption('label'),
                labelPlural: $input->getOption('label-plural'),
            );
        } catch (\LogicException|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('Field "%s" added to "%s", verified against information_schema.', $field, $entity));

        return Command::SUCCESS;
    }
}
