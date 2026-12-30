<?php

declare(strict_types=1);

namespace Xplaya\Core\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Xplaya\Core\Access\Install\InstallException;
use Xplaya\Core\Access\Install\InstallInput;
use Xplaya\Core\Admin\Install\InstallService;

/**
 * The installer without a browser. Asks what it was not given; the two
 * passwords are never options, so they do not stay in the shell history.
 */
#[AsCommand(
    name: 'xplaya:install',
    description: 'Instala una instancia nueva: esquema, datos base, primer administrador y .env.local',
)]
final class InstallCommand extends Command
{
    /** option => [property of InstallInput, question, default] */
    private const OPTIONS = [
        'db-host' => ['dbHost', 'Servidor de la base de datos', '127.0.0.1'],
        'db-port' => ['dbPort', 'Puerto', '3306'],
        'db-name' => ['dbName', 'Nombre de la base de datos', null],
        'db-user' => ['dbUser', 'Usuario de la base de datos', null],
        'admin-name' => ['adminName', 'Nombre del primer administrador', null],
        'admin-email' => ['adminEmail', 'Correo del primer administrador', null],
        'locale' => ['locale', 'Idioma (es_ES o en_US)', 'es_ES'],
        'timezone' => ['timeZone', 'Zona horaria', 'America/Santiago'],
        'date-format' => ['dateFormat', 'Formato de fecha (dmy, mdy, ymd)', 'dmy'],
        'time-format' => ['timeFormat', 'Formato de hora (24h, 12h)', '24h'],
        'currency-code' => ['currencyCode', 'Código de la moneda base', 'CLP'],
        'currency-name' => ['currencyName', 'Nombre de la moneda base', 'Peso Chileno'],
        'currency-symbol' => ['currencySymbol', 'Símbolo de la moneda base', '$'],
        'url' => ['appUrl', 'Dirección pública (puede quedar vacía)', ''],
        'mailer-dsn' => ['mailerDsn', 'Servidor de correo MAILER_DSN (puede quedar vacío)', ''],
        'mail-from' => ['mailFrom', 'Remitente de los correos (puede quedar vacío)', ''],
    ];

    public function __construct(private readonly InstallService $installer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        foreach (self::OPTIONS as $name => [, $question]) {
            $this->addOption($name, null, InputOption::VALUE_REQUIRED, $question);
        }
        $this->setHelp('Sin preguntas (-n), las claves se leen de XPLAYA_DB_PASSWORD y XPLAYA_ADMIN_PASSWORD (o su hash bcrypt en XPLAYA_ADMIN_PASSWORD_HASH).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $data = [];
        foreach (self::OPTIONS as $name => [$property, $question, $default]) {
            $value = $input->getOption($name);
            if ($value === null) {
                $value = $input->isInteractive() ? $io->ask($question, $default === '' ? null : $default) : $default;
            }
            $data[$property] = (string) $value;
        }
        $data['dbPassword'] = $this->secret($io, $input, 'XPLAYA_DB_PASSWORD', 'Clave de la base de datos');
        $data['adminPasswordHash'] = (string) getenv('XPLAYA_ADMIN_PASSWORD_HASH');
        $data['adminPassword'] = $data['adminPasswordHash'] !== '' ? '' : $this->secret($io, $input, 'XPLAYA_ADMIN_PASSWORD', 'Contraseña del administrador');

        try {
            $pending = $this->installer->install(InstallInput::fromArray($data), $_SERVER['DATABASE_URL'] ?? null);
        } catch (InstallException $e) {
            $io->error(match ($e->reason) {
                'installed' => 'Esta instancia ya está instalada (config/installed.lock o DATABASE_URL configurada).',
                'database_not_empty' => 'La base ya tiene tablas de xPlaya. El instalador solo trabaja sobre una base sin ellas.',
                'fields' => 'Datos incorrectos o faltantes: ' . implode(', ', array_keys($e->fieldErrors)),
                default => $e->getMessage(),
            });

            return Command::FAILURE;
        }

        $io->success('Instalación terminada.');
        if ($pending !== []) {
            $io->warning('Quedó pendiente a mano: ' . implode(', ', $pending) . '. Ver INSTALL.md.');
        }

        return Command::SUCCESS;
    }

    private function secret(SymfonyStyle $io, InputInterface $input, string $variable, string $question): string
    {
        $value = getenv($variable);
        if (is_string($value) && $value !== '') {
            return $value;
        }

        return $input->isInteractive() ? (string) $io->askHidden($question) : '';
    }
}
