<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * Sets or resets a human user's login password (docs/13): without a UI,
 * this is the only way one gets set - the same reasoning as
 * xplaya:api-credential:create for service tokens (docs/12 §6). Uses
 * findIdByEmail(), never findActiveByEmail(): the whole point is to set
 * the FIRST password for a seeded user who does not have one yet, which
 * findActiveByEmail() would treat as "no such user" (see
 * HumanUserGatewayInterface's own docblock on why those two are separate).
 */
#[AsCommand(
    name: 'xplaya:user:set-password',
    description: 'Sets the login password of an existing human user (user_type=regular)',
)]
final class SetHumanPasswordCommand extends Command
{
    public function __construct(
        private readonly HumanUserGatewayInterface $users,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Email of an existing regular user, e.g. camila.soto@example.com');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = (string) $input->getArgument('email');

        $userId = $this->users->findIdByEmail($email);
        if ($userId === null) {
            $io->error(sprintf('No hay un usuario regular (no eliminado) con el email "%s".', $email));

            return Command::FAILURE;
        }

        $password = $io->askHidden('Contraseña nueva (no se muestra en pantalla)');
        $confirmation = $io->askHidden('Repite la contraseña');

        if ($password === null || $password === '') {
            $io->error('La contraseña no puede estar vacía.');

            return Command::FAILURE;
        }

        if ($password !== $confirmation) {
            $io->error('Las dos contraseñas no coinciden.');

            return Command::FAILURE;
        }

        // hashPassword() only reads the object's CLASS, to look up which
        // algorithm security.yaml's password_hashers maps it to - it never
        // reads getPassword() on this throwaway instance.
        $placeholder = new XplayaUser($userId, '', $email, null, []);
        $hash = $this->hasher->hashPassword($placeholder, $password);

        $this->users->updatePasswordHash($userId, $hash);

        $io->success(sprintf('Contraseña actualizada para "%s".', $email));

        return Command::SUCCESS;
    }
}
