<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Help\HelpEntry;

/**
 * Storage of help entries (xplaya_help and xplaya_help_context).
 * Configuration written only through HelpAdministrator and the importer: a
 * small table with no row ACL.
 */
interface HelpGatewayInterface
{
    /**
     * Creates the entry, or replaces the one with the same key (bringing it
     * back if it was deleted). Rewrites its context index.
     *
     * @return string The id of the row that holds it: the entry's own, or
     *                that of the row it replaced.
     */
    public function save(HelpEntry $entry): string;

    /** Soft delete. */
    public function delete(string $id): void;

    public function find(string $id): ?HelpEntry;

    public function findByKey(string $key): ?HelpEntry;

    /** @return list<HelpEntry> Every non-deleted entry, active or not, by order. */
    public function findAll(): array;

    /** @return list<HelpEntry> The active entries that carry any of these contexts, by order. */
    public function findActiveByContexts(array $contexts): array;

    /**
     * @param list<string> $roleIds
     * @return list<string> Those of the ids that are the id of an existing role.
     */
    public function existingRoleIds(array $roleIds): array;
}
