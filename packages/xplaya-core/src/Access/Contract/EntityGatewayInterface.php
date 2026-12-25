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
     * Id del registro vecino a $id en el orden por defecto del listado
     * (más reciente primero), dentro del alcance dado. $newer = true
     * devuelve el que está justo arriba en el listado; false, el de
     * justo abajo. Null si no hay vecino en esa dirección.
     */
    public function fetchNeighbourId(string $table, string $id, ?QueryFragment $scope, bool $newer): ?string;

    /**
     * fetchRow(), but the row stays locked (SELECT ... FOR UPDATE) until the
     * surrounding transaction ends: any other transaction that tries to lock
     * or write that row waits for this one.
     *
     * The lock is only worth something inside a transaction - outside one it
     * is released as soon as the query returns. Rather than hand back a row
     * that looks protected and is not, an implementation must refuse to run
     * without an active transaction.
     *
     * @return array<string, mixed>|null Same as fetchRow().
     * @throws \LogicException When no transaction is active.
     */
    public function fetchRowForUpdate(string $table, string $id, ?QueryFragment $scope): ?array;

    /**
     * @param array<string, mixed> $filters Column => value, simple equality
     * @param array<string, string> $orderBy Column => 'asc'|'desc'
     * @param array<int, string> $searchColumns Columnas OR-LIKEadas entre si
     *        cuando $searchTerm viene con algo - un no-op (como un $filters
     *        vacio) cuando $searchTerm es null o vacio, o cuando esta lista
     *        misma esta vacia.
     * @param ?array{column: string, from: ?string, to: ?string} $period Same period an aggregate takes.
     * @param array<int, array{column: string, format: ?string, value: string}> $buckets Same groups an aggregate takes.
     * @return array<int, array<string, mixed>>
     */
    public function fetchRows(string $table, ?QueryFragment $scope, array $filters, array $orderBy, int $limit, int $offset, array $searchColumns = [], ?string $searchTerm = null, ?array $period = null, array $buckets = []): array;

    /**
     * @param array<string, mixed> $filters
     * @param array<int, string> $searchColumns
     * @param ?array{column: string, from: ?string, to: ?string} $period
     * @param array<int, array{column: string, format: ?string, value: string}> $buckets
     */
    public function countRows(string $table, ?QueryFragment $scope, array $filters, array $searchColumns = [], ?string $searchTerm = null, ?array $period = null, array $buckets = []): int;

    /**
     * Grouped numbers over the rows the scope allows, in ONE query. Physical
     * names only; the logical side (readable fields, types, caps) is
     * DataAccess::aggregate()'s job.
     *
     * Each returned row has 'g' (group key, '' when the record has none, absent
     * without $group), 's' (series key, same rules) and one entry per measure
     * alias. Groups come ordered by key when $group has a date $format, and by
     * the first measure descending otherwise; $limit > 0 caps the rows.
     *
     * @param array<string, mixed> $filters Column => value (scalar = equality, list = one of)
     * @param array{column: string, from: ?string, to: ?string}|null $period Both ends inclusive, 'Y-m-d'
     * @param array{column: string, format: ?string}|null $group
     * @param array{column: string, format: ?string}|null $series
     * @param list<array{alias: string, function: string, column: ?string, filters: array<string, mixed>, denominatorFilters: array<string, mixed>}> $measures function: count|sum|avg|ratio
     * @param array{column: string, format: ?string, mode: string, values: list<string>}|null $groupFilter mode: in|notIn, on the group key
     * @param list<array{column: string, format: ?string, value: string}> $buckets Groups already chosen: only records inside every one of them count
     * @param ?string $excludeId Id of one record left out
     * @return array<int, array<string, mixed>>
     */
    public function aggregateRows(
        string $table,
        ?QueryFragment $scope,
        array $filters,
        ?array $period,
        ?array $group,
        ?array $series,
        array $measures,
        ?array $groupFilter,
        int $limit,
        array $buckets = [],
        ?string $excludeId = null,
    ): array;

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

    /**
     * Adds $delta (negative to subtract) to a numeric column in ONE statement:
     * `column = column + delta`, evaluated by the database. It never reads
     * the value and writes it back, so two callers adjusting the same row at
     * the same time cannot overwrite each other - update() takes absolute
     * values and cannot promise that.
     *
     * A NULL column counts as zero. $delta is a plain decimal number in a
     * string ('10', '-2.5'), not a float, so that no precision is lost on
     * the way. The column must be numeric; this method does not check it.
     *
     * $alsoSet are extra columns written by the same statement (for example
     * the audit column of whoever made the change), so the adjustment and its
     * bookkeeping can never be separated.
     *
     * @param array<string, mixed> $alsoSet Column => value
     * @throws \InvalidArgumentException When $delta is not a plain decimal number.
     * @throws \LogicException When the row does not exist or is soft-deleted:
     *         an adjustment that silently does nothing would leave a caller
     *         believing a balance moved when it did not.
     */
    public function adjustNumeric(string $table, string $id, string $column, string $delta, array $alsoSet = []): void;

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
