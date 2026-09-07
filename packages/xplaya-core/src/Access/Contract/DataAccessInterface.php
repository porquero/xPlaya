<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\Query\ResultCollection;
use Xplaya\Core\Access\UserContext;

/**
 * The single entry point to any read or write of the business entities.
 * No repository, application service, HTTP controller, or third-party
 * plugin/BI tool builds its own permission WHERE clause or decides which
 * fields to return - everything goes through here. See
 * docs/03-data-access-layer.md for the full design.
 *
 * $entityType is always a name from entity_type (e.g. 'Account'), never a
 * domain class name - keeps this interface agnostic of how each entity is
 * modeled under Schema/Definition.
 */
interface DataAccessInterface
{
    /**
     * @return array<string, mixed>|null null if it does not exist or there is no read access
     */
    public function find(string $entityType, string $id, UserContext $actor): ?array;

    public function list(string $entityType, QueryCriteria $criteria, UserContext $actor): ResultCollection;

    /**
     * @param array<string, mixed> $data
     * @return string The id of the created record
     */
    public function create(string $entityType, array $data, UserContext $actor): string;

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $entityType, string $id, array $changes, UserContext $actor): void;

    /**
     * Soft delete only - sets `deleted = 1`, never a physical DELETE. See docs/00.
     */
    public function delete(string $entityType, string $id, UserContext $actor): void;

    /**
     * Navigates a relationship from a source record, re-evaluating the full
     * ACL of the target entity - never inherits the source's permission
     * "by proxy". See docs/03, relate() section.
     */
    public function relate(
        string $sourceEntityType,
        string $sourceId,
        string $relationName,
        QueryCriteria $criteria,
        UserContext $actor,
    ): ResultCollection;

    /**
     * Narrow substring search over one entity's label field (its first
     * Layout::listFields entry, by convention - docs/21) for relation
     * pickers. Deliberately NOT the generic filter language docs/12 §6
     * reserves for later - this does exactly one thing, a LIKE on a
     * single column, under the exact same ACL as list()/find(). Degrades
     * to an unfiltered list (never an error) when the entity declares no
     * usable label field, or when this actor cannot read it - a picker is
     * more useful showing something than refusing outright.
     *
     * $total here is simply count($rows) (capped at $limit) - a picker has
     * no pagination, so the exact size of the full match set is not worth
     * a second query, unlike list()'s $total.
     *
     * $excludeRelatedToType/$excludeRelatedToId (docs/25) are an optional
     * pair: when both are given, rows already pointing at that specific
     * record via a BelongsTo back to it are left out of the result - the
     * "Seleccionar registros relacionados" picker (docs/21) passes its own
     * type/id here so it never re-offers what its table already lists.
     * Silently ignored (falls back to unfiltered) if $entityType has no
     * such relation - a stale request degrades, it does not fail.
     *
     * $onlyUnassignedTo (docs/26, "Solo disponibles", on by default in that
     * same picker): when true and $excludeRelatedToType is given, rows are
     * required to have that BelongsTo column completely empty - stricter
     * than $excludeRelatedToId, which only rules out rows pointing at ONE
     * particular record. This is what stops a record already belonging to
     * a different parent of the same relation from being re-offered (and
     * silently re-parented) here. Takes priority over $excludeRelatedToId
     * when both are given.
     */
    public function searchLabel(
        string $entityType,
        string $term,
        UserContext $actor,
        int $limit = 20,
        ?string $excludeRelatedToType = null,
        ?string $excludeRelatedToId = null,
        bool $onlyUnassignedTo = false,
    ): ResultCollection;
}
