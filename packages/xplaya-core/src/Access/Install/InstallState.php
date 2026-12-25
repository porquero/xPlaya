<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Install;

/**
 * Decides whether this instance is already installed, without touching the
 * database: a database that is down must never bring the installer back.
 * The third guard, a database that already has the engine tables, is checked
 * by the installer itself once it has credentials.
 */
final class InstallState
{
    public const MARKER = 'config/installed.lock';

    public static function isInstalled(string $projectDir, ?string $databaseUrl): bool
    {
        return is_file($projectDir . '/' . self::MARKER) || self::isConfigured($databaseUrl);
    }

    /** True for any database URL other than the examples shipped with the project. */
    public static function isConfigured(?string $databaseUrl): bool
    {
        $url = trim((string) $databaseUrl);

        return $url !== '' && !str_contains($url, '://USUARIO:') && !str_contains($url, '/BASEDATOS');
    }
}
