<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Query\QueryFragment;

/**
 * The SQL half of DataAccess, behind a port so that the orchestration -
 * ACL resolution, field masking, name translation, payload validation -
 * can be read, reviewed and tested without a database in the room.
 *
 * Everything here speaks PHYSICAL names: tables and snake_case columns.
 * The camelCase boundary is DataAccess's job and stops here.
 *
 * The scope fragment is always applied with AND. An implementation that
 * makes it optional, or that lets a caller widen it, defeats the entire
 * design.
 */
interface EntityGatewayInterface
{
    /** @return array<string, mixed>|null Raw row, or null if it does not exist or falls outside the scope. */
    public function fetchRow(string $table, string $id, ?QueryFragment $scope): ?array;

    /**
     * @param array<string, mixed> $filters Column => value, simple equality
     * @param array<string, string> $orderBy Column => 'asc'|'desc'
     * @param array<int, string> $searchColumns Columnas OR-LIKEadas entre si
     *        cuando $searchTerm viene con algo - un no-op (como un $filters
     *        vacio) cuando $searchTerm es null o vacio, o cuando esta lista
     *        misma esta vacia.
     * @return array<int, array<string, mixed>>
     */
    public function fetchRows(string $table, ?QueryFragment $scope, array $filters, array $orderBy, int $limit, int $offset, array $searchColumns = [], ?string $searchTerm = null): array;

    /**
     * @param array<string, mixed> $filters
     * @param array<int, string> $searchColumns
     */
    public function countRows(string $table, ?QueryFragment $scope, array $filters, array $searchColumns = [], ?string $searchTerm = null): int;

    /**
     * Case-insensitive substring match (LIKE) on exactly one column -
     * relation pickers, deliberately not a generic filter
     * language reserved for later. $term is escaped for LIKE's
     * own wildcards (%, _) by the implementation before being embedded in
     * a bound parameter; it is never concatenated into SQL.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchRows(string $table, ?QueryFragment $scope, string $column, string $term, int $limit): array;

    /**
     * Rows of $table reachable from a record on the other side of a
     * dedicated junction table (Account -> Contacts via account_contact).
     *
     * @param array<string, string> $orderBy
     * @return array<int, array<string, mixed>>
     */
    public function fetchRowsViaJunction(
        string $table,
        string $junctionTable,
        string $targetColumn,
        string $sourceColumn,
        string $sourceId,
        ?QueryFragment $scope,
        array $orderBy,
        int $limit,
        int $offset,
        array $extraJunctionConditions = [],
    ): array;

    public function countRowsViaJunction(
        string $table,
        string $junctionTable,
        string $targetColumn,
        string $sourceColumn,
        string $sourceId,
        ?QueryFragment $scope,
        array $extraJunctionConditions = [],
    ): int;

    /** @param array<string, mixed> $columns */
    public function insert(string $table, array $columns): void;

    /** @param array<string, mixed> $columns */
    public function update(string $table, string $id, array $columns): void;

    /** Soft delete: sets deleted = 1. Never a physical DELETE. */
    public function softDelete(string $table, string $id): void;

    /**
     * Sets a record's teams to exactly $teamIds in entity_team.
     *
     * Implementations must UPDATE rather than INSERT when a row already
     * exists for the pair, even a soft-deleted one: the unique key does not
     * include `deleted`, so re-linking a previously unlinked pair collides
     * on a blind insert. This is an access-layer responsibility; no caller
     * should ever learn about it.
     *
     * @param array<int, string> $teamIds
     */
    public function replaceTeams(string $entityType, string $entityId, array $teamIds): void;

    /**
     * B004: links one pair through a dedicated ManyToMany junction table -
     * the write counterpart of fetchRowsViaJunction(). Implementations must
     * UPDATE rather than INSERT when a row already exists for the pair,
     * even a soft-deleted one - same tombstone-safe reasoning as
     * replaceTeams() (the unique key does not include `deleted`) - and must
     * be a no-op (never a duplicate-key error) when the pair is already
     * linked and not deleted.
     */
    public function linkViaJunction(string $junctionTable, string $sourceColumn, string $sourceId, string $targetColumn, string $targetId): void;

    /** Soft-deletes the pair's row in the junction table - never a physical DELETE, same as softDelete(). */
    public function unlinkViaJunction(string $junctionTable, string $sourceColumn, string $sourceId, string $targetColumn, string $targetId): void;

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function transactional(callable $operation): mixed;
}
