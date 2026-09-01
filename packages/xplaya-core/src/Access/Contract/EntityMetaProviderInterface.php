<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\Meta\EntityMeta;

/**
 * How the engine asks for an entity's metadata, without learning anything
 * about where metadata comes from (docs/04 §1).
 *
 * Phase 1 implements it over hand-written PHP definitions; Phase 2 will
 * implement it over `entity_definition` / `field_definition` rows, or over
 * both at once. ScopeResolver, FieldSecurity and DataAccess are typed
 * against this interface precisely so that neither swap reaches them -
 * deptrac enforces it, they cannot even import the Phase 1 classes.
 */
interface EntityMetaProviderInterface
{
    /** @throws UnknownEntityException */
    public function get(string $entityType): EntityMeta;

    public function has(string $entityType): bool;

    /** @return array<string, EntityMeta> */
    public function all(): array;
}
