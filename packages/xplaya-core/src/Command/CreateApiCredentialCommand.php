<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\ServiceCredentialGatewayInterface;
use Xplaya\Core\Security\ServiceCredential\ApiTokenCodec;

/**
 * Provisions a service credential (docs/12 section 6): without a UI, this
 * is the only way one gets created. The plaintext token is shown exactly
 * once, here, and never again - only its verifier hash is ever persisted
 * (ApiTokenCodec::hash()). Losing it means issuing a new one; this command
 * does not implement rotation.
 */
#[AsCommand(
    name: 'xplaya:api-credential:create',
    description: 'Provisions a new service credential (user_type=service) and assigns it a role',
)]
final class CreateApiCredentialCommand extends Command
{
    public function __construct(
        private readonly ServiceCredentialGatewayInterface $credentials,
        private readonly IdGeneratorInterface $ids,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Human-readable label, e.g. "Autofocus production"')
            ->addArgument('role', InputArgument::REQUIRED, 'Name of an existing role to assign, e.g. "Integration Service"');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $name = (string) $input->getArgument('name');
        $roleName = (string) $input->getArgument('role');

        $role = $this->credentials->findRoleByName($roleName);
        if ($role === null) {
            $io->error(sprintf('No role named "%s" exists.', $roleName));

            return Command::FAILURE;
        }

        $token = ApiTokenCodec::generate();
        $id = $this->ids->generate();

        $this->credentials->insertServiceCredential($id, $name, $token->selector, $token->verifierHash);
        $this->credentials->assignRole($id, $role['id']);

        $io->success(sprintf('Service credential "%s" created (id %s), role "%s" assigned.', $name, $id, $roleName));
        $io->warning('The token below is shown once and never stored - copy it now.');
        $io->writeln($token->plaintext);

        return Command::SUCCESS;
    }
}
