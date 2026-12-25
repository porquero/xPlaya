<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Install;

use Xplaya\Core\Access\Contract\InstallConfigWriterInterface;
use Xplaya\Core\Access\Install\InstallException;
use Xplaya\Core\Access\Install\InstallInput;

/**
 * Writes .env.local, keeping any other line it already had. Values go between
 * single quotes, which Dotenv reads literally.
 */
final class EnvFileWriter implements InstallConfigWriterInterface
{
    public function __construct(private readonly string $projectDir)
    {
    }

    public function write(InstallInput $input, string $serverVersion): array
    {
        $env = self::variables($input, $serverVersion);
        $path = $this->projectDir . '/.env.local';

        $lines = [];
        foreach (is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            $key = trim(explode('=', preg_replace('/^\s*export\s+/', '', $line) ?? $line, 2)[0]);
            if (!isset($env[$key])) {
                $lines[] = $line;
            }
        }
        foreach ($env as $key => $value) {
            $lines[] = $key . "='" . $value . "'";
        }

        // Written aside and renamed, so a half written file is never read.
        $temporary = $path . '.tmp';
        if (@file_put_contents($temporary, implode("\n", $lines) . "\n") === false) {
            throw new InstallException('not_writable', '.env.local');
        }
        @chmod($temporary, 0640);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new InstallException('not_writable', '.env.local');
        }

        return $env;
    }

    /** @return array<string, string> */
    public static function variables(InstallInput $input, string $serverVersion): array
    {
        // Percent-encoded so no character can break the URL, and "%" doubled
        // because Symfony's "resolve:" reads a single one as a parameter.
        $encode = static fn (string $value): string => str_replace('%', '%%', rawurlencode($value));

        $env = [
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'APP_SECRET' => bin2hex(random_bytes(32)),
            'INSTANCE_ID' => 'x' . bin2hex(random_bytes(4)),
            'DATABASE_URL' => sprintf(
                'mysql://%s:%s@%s:%d/%s?serverVersion=%s&charset=utf8mb4',
                $encode($input->dbUser),
                $encode($input->dbPassword),
                $input->dbHost,
                (int) $input->dbPort,
                $input->dbName,
                $serverVersion,
            ),
            'XPLAYA_LOCALE' => $input->locale,
        ];
        foreach (['APP_URL' => $input->appUrl, 'MAILER_DSN' => $input->mailerDsn, 'MAILER_FROM' => $input->mailFrom] as $key => $value) {
            if ($value !== '') {
                $env[$key] = $value;
            }
        }

        return $env;
    }
}
