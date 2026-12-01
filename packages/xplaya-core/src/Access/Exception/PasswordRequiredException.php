<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * Un usuario de tipo Regular se crea sin contraseña: quedaría activo pero
 * sin forma de iniciar sesión. Extiende AccessException para fluir por el
 * mismo catch que ya muestra cualquier otro rechazo de guardado.
 *
 * @api
 */
final class PasswordRequiredException extends AccessException
{
    public function __construct()
    {
        parent::__construct('Un usuario de tipo Regular necesita una contraseña para poder iniciar sesión.');
    }
}
