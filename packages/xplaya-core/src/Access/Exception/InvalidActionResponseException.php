<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * La respuesta a un registro con botones de acción no es válida: no es una de
 * las acciones que ese registro ofrece, o ya había sido respondido y la
 * respuesta no se cambia. Extiende AccessException para fluir por el mismo
 * catch que cualquier otro rechazo de guardado, y la API externa la mapea a
 * 422 igual que a las demás.
 *
 * @api
 */
final class InvalidActionResponseException extends AccessException
{
    public const NOT_OFFERED = 'notOffered';
    public const ALREADY_ANSWERED = 'alreadyAnswered';

    public function __construct(public readonly string $field, public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::ALREADY_ANSWERED => "El campo {$field} ya tiene una respuesta y no se puede cambiar.",
            default => "El valor de {$field} no es una de las acciones que ofrece este registro.",
        });
    }
}
