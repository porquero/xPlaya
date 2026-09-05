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
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;

/**
 * Grants or revokes User.isAdmin (docs/17) - the ONLY door, same reasoning
 * as xplaya:user:set-password: isAdmin is FieldVisibility::Internal, so it
 * never appears in the generic entity CRUD (docs/14) regardless of who
 * holds "edit" on User - a deliberate axis apart from the row/field
 * permission engine, gating only the schema-administration screens
 * (#[IsGranted('ROLE_ADMIN')]) that docs/10 §7 left console-only.
 */
#[AsCommand(
    name: 'xplaya:user:set-admin',
    description: 'Otorga o revoca el privilegio de administrador (User.isAdmin) a un usuario humano existente',
)]
final class SetAdminCommand extends Command
{
    public function __construct(private readonly HumanUserGatewayInterface $users)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Email de un usuario regular existente, p. ej. camila.soto@example.com')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Revoca el privilegio en vez de otorgarlo');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = (string) $input->getArgument('email');
        $grant = !$input->getOption('revoke');

        $userId = $this->users->findIdByEmail($email);
        if ($userId === null) {
            $io->error(sprintf('No hay un usuario regular (no eliminado) con el email "%s".', $email));

            return Command::FAILURE;
        }

        $this->users->setAdmin($userId, $grant);

        $io->success($grant
            ? sprintf('"%s" ahora es administrador: puede entrar a /admin/schema.', $email)
            : sprintf('Se revocó el privilegio de administrador a "%s".', $email));

        return Command::SUCCESS;
    }
}
