<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\UserContext;

/**
 * Lo que DataAccess le pide al historial de actividad al escribir un
 * registro. Se llama dentro de la misma transacción de la escritura: si el
 * guardado se deshace, la entrada también.
 *
 * Si la entidad tiene el historial apagado (EntityMeta::$recordsHistory)
 * las tres operaciones no hacen nada.
 */
interface ActivityRecorderInterface
{
    public function recordCreated(EntityMeta $meta, string $id, UserContext $actor): void;

    /**
     * @param array<string, mixed> $before Fila existente, con nombres de columna
     * @param array<string, mixed> $changes Lo que el guardado escribe, con nombres de columna
     */
    public function recordUpdated(EntityMeta $meta, string $id, array $before, array $changes, UserContext $actor): void;

    public function recordDeleted(EntityMeta $meta, string $id, UserContext $actor): void;
}
