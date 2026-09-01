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
}
