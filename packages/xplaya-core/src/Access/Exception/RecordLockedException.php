<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * A person tried to edit or delete a record that is locked. It is a business
 * rule about the record's state, not a role permission, so the API maps it to
 * 422; it extends AccessException so every controller that already catches
 * that reports it without new code.
 *
 * @api
 */
final class RecordLockedException extends AccessException
{
    public function __construct(
        public readonly string $entityType,
        public readonly string $id,
    ) {
        parent::__construct('Este registro está bloqueado: no se puede modificar ni eliminar hasta que se desbloquee.');
    }
}
