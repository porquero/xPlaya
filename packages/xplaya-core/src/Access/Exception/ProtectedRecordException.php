<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/** A change was attempted on a record the system itself relies on (see SystemRecords). */
final class ProtectedRecordException extends AccessException
{
    public function __construct(string $entityType, string $id)
    {
        parent::__construct(sprintf('El registro %s "%s" es del sistema: las reglas automáticas dependen de él y no se puede modificar ni borrar.', $entityType, $id));
    }
}
