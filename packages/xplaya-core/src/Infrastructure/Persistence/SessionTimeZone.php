<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\SessionTimeZoneInterface;

/**
 * La sesión de MariaDB se fija con el desfase actual de la zona (+HH:MM)
 * en vez de su nombre: los nombres exigen que el servidor tenga cargadas
 * sus tablas de zonas, y no siempre las tiene. xplaya.pdo y la conexión de
 * DBAL comparten el mismo manejador, así que una sola sentencia alcanza a
 * las dos.
 */
final class SessionTimeZone implements SessionTimeZoneInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function apply(?string $timeZone): void
    {
        if ($timeZone === null || $timeZone === '' || !in_array($timeZone, \DateTimeZone::listIdentifiers(), true)) {
            return;
        }

        date_default_timezone_set($timeZone);

        $offset = (new \DateTimeZone($timeZone))->getOffset(new \DateTimeImmutable('now'));
        $sign = $offset < 0 ? '-' : '+';
        $absolute = abs($offset);

        $this->pdo->exec(sprintf("SET time_zone = '%s%02d:%02d'", $sign, intdiv($absolute, 3600), intdiv($absolute % 3600, 60)));
    }
}
