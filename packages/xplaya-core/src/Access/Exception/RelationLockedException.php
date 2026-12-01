<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * Se intentó agregar, seleccionar, quitar o modificar los registros de una
 * relación que una dependencia deja de solo lectura según el estado actual
 * del registro padre. Extiende AccessException para fluir por los mismos
 * catch de los controladores; en la API se mapea a 422 (es una regla de
 * negocio por estado, no un permiso de rol). Se rechaza de forma explícita
 * y nunca se ignora: cada operación sobre una relación es una acción
 * puntual, y descartarla sin avisar dejaría a la persona creyendo que se hizo.
 *
 * @api
 */
final class RelationLockedException extends AccessException
{
    public function __construct(
        public readonly string $entityType,
        public readonly string $relation,
    ) {
        parent::__construct(sprintf(
            'Los registros relacionados "%s" de %s están bloqueados mientras el registro esté en su estado actual.',
            $relation,
            $entityType,
        ));
    }
}
