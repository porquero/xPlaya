<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Pone en vigor la zona horaria del sistema para lo que queda de la
 * ejecución: la zona por defecto de PHP y la de la sesión de la base de
 * datos, de modo que toda fecha y hora que el sistema genera (creación y
 * modificación de un registro, NOW(), la fecha actual de una fórmula) y
 * toda fecha y hora que se muestra usen la misma.
 */
interface SessionTimeZoneInterface
{
    /** Null deja la zona del servidor tal como está. Un identificador desconocido se ignora. */
    public function apply(?string $timeZone): void;
}
