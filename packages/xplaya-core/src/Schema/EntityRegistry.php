<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema;

use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;

/**
 * Phase 1's implementation of the metadata registry: it collects whatever
 * EntityDefinition services are registered - core's six fixed entities plus
 * whatever a client bundle contributes by tagging its own - and hands the
 * engine their EntityMeta.
 *
 * Adding an entity is dropping in one tagged class; no file here changes.
 * And when Phase 2 arrives, a second implementation of
 * EntityMetaProviderInterface reading `entity_definition` rows replaces or
 * joins this one without the engine noticing (docs/04 §1).
 */
final class EntityRegistry implements EntityMetaProviderInterface
{
    /** @var array<string, EntityMeta>|null Built once, on first access. */
    private ?array $metaByName = null;

    /**
     * @param iterable<EntityDefinition> $definitions Injected as a tagged
     *        iterator by the container; a plain array in unit tests.
     */
    public function __construct(
        private readonly iterable $definitions,
        private readonly TableNaming $naming = new TableNaming(),
    )
    {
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

        $metaByName = [];
        foreach ($this->definitions as $definition) {
            $name = $definition->name();

            // With an open registry, two bundles can both claim 'Account'
            // and one would silently win. Fail loudly at boot instead of
            // resolving permissions against whichever was tagged last.
            if (isset($metaByName[$name])) {
                throw new \LogicException(sprintf(
                    'Duplicate entity definition for "%s": two sources both declare it.',
                    $name,
                ));
            }

            $metaByName[$name] = $definition->toMeta($this->naming);
        }

        return $this->metaByName = $metaByName;
    }

    /**
     * Parte del contrato (EntityMetaProviderInterface::invalidate(), docs/10
     * bug fix) pero sin nada real que hacer aca: los EntityDefinition
     * inyectados son servicios de codigo, no filas de una tabla - no hay
     * escritura en este proceso que pueda dejarlos desactualizados. Se
     * limpia igual, por las dudas y por uniformidad con las otras dos
     * implementaciones (DbEntityMetaProvider, CompositeEntityMetaProvider),
     * nunca porque haga falta.
     */
    public function invalidate(): void
    {
        $this->metaByName = null;
    }
}
