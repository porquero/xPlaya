<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\Meta\EntityMeta;

/**
 * Combines the two origins docs/10 §5 resolved the bootstrapping cycle
 * with: EntityRegistry (code - User, Team, Role, Account, Contact, Task,
 * and always the system entities) and DbEntityMetaProvider
 * (entity_definition rows - business entities created via
 * Admin\SchemaSynchronizer). This is now what EntityMetaProviderInterface
 * resolves to; the engine (ScopeResolver, FieldSecurity, DataAccess) still
 * only ever sees the interface, so neither origin - nor this merge - is
 * something it can notice (docs/04 §1).
 *
 * Same duplicate-name guard as EntityRegistry::all(), for the same reason:
 * a hand-written entity and a DB-created one both claiming 'Account' should
 * fail loudly at first use, not resolve to whichever happened to be read last.
 */
final class CompositeEntityMetaProvider implements EntityMetaProviderInterface
{
    /** @var array<string, EntityMeta>|null */
    private ?array $metaByName = null;

    public function __construct(
        private readonly EntityRegistry $codeDefinitions,
        private readonly DbEntityMetaProvider $dbDefinitions,
    ) {
    }

    public function get(string $entityType): EntityMeta
    {
        return $this->all()[$entityType] ?? throw new UnknownEntityException($entityType);
    }

    public function has(string $entityType): bool
    {
        return isset($this->all()[$entityType]);
    }

    /** @return array<string, EntityMeta> */
    public function all(): array
    {
        if ($this->metaByName !== null) {
            return $this->metaByName;
        }

        $metaByName = $this->codeDefinitions->all();

        foreach ($this->dbDefinitions->all() as $name => $meta) {
            if (isset($metaByName[$name])) {
                throw new \LogicException(sprintf(
                    'Duplicate entity definition for "%s": a hand-written class and an entity_definition row both claim it.',
                    $name,
                ));
            }

            $metaByName[$name] = $meta;
        }

        return $this->metaByName = $metaByName;
    }
}
