<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lectura del historial de actividad de un registro. La escritura de las
 * entradas pasa por EntityGatewayInterface, para que comparta transacción con
 * el guardado que la origina.
 */
interface ActivityGatewayInterface
{
    /**
     * Las entradas de un registro, de la más nueva a la más antigua.
     *
     * @return array<int, array{id: string, kind: string, actorUserId: string, ruleId: ?string, body: ?string, changedFields: ?string, createdAt: string}>
     */
    public function findForParent(string $parentType, string $parentId, int $limit, int $offset): array;

    /**
     * Entradas de TODOS los registros, de la más nueva a la más antigua, con
     * filtros opcionales por entidad, persona (o regla) que la originó y tipo.
     * Quien la usa debe comprobar el acceso de cada entrada a su registro.
     *
     * @return array<int, array{id: string, parentType: string, parentId: string, kind: string, actorUserId: string, ruleId: ?string, body: ?string, changedFields: ?string, createdAt: string}>
     */
    public function search(?string $parentType, ?string $actorUserId, ?string $kind, int $limit, int $offset): array;

    /**
     * Quiénes aparecen alguna vez como autores en el historial (ids de usuario).
     *
     * @return array<int, string>
     */
    public function actorIds(): array;

    /**
     * Borrado lógico de un comentario de una persona, solo si lo escribió
     * $actorUserId y pertenece a ese registro. false si no hay nada que borrar
     * (otro autor, otro registro, ya borrado, o no es un comentario).
     */
    public function deleteComment(string $commentId, string $parentType, string $parentId, string $actorUserId): bool;

    /**
     * Reemplaza el texto de todos los comentarios de un registro (de personas
     * y de automatizaciones) por letras X, una por carácter. Devuelve cuántos.
     */
    public function blankComments(string $parentType, string $parentId): int;
}
