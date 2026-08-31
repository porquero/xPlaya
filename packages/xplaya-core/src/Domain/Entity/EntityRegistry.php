<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

use Xplaya\Core\Access\Exception\UnknownEntityException;

/**
 * The entity catalog, assembled from whatever EntityDefinition services are
 * registered - core's six fixed entities plus whatever a client bundle
 * contributes by tagging its own definition 'xplaya.entity'. Adding an
 * entity never means editing this class (see docs/07 §3.1).
 *
 * This is also the seam Phase 2's dynamic Entity Manager plugs into: a
 * service that reads stored metadata and yields EntityDefinition objects is
 * just one more contributor to this iterable - nothing downstream changes.
 */
final class EntityRegistry
{
    /** @var array<string, EntityDefinition>|null Indexed lazily, once. */
    private ?array $byName = null;

    /**
     * @param iterable<EntityDefinition> $definitions Injected as a tagged
     *        iterator by the container; a plain array in unit tests.
     */
    public function __construct(private readonly iterable $definitions)
    {
    }

    public function get(string $entityType): EntityDefinition
    {
        return $this->all()[$entityType] ?? throw new UnknownEntityException($entityType);
    }

    public function has(string $entityType): bool
    {
        return isset($this->all()[$entityType]);
    }

    /** @return array<string, EntityDefinition> */
    public function all(): array
    {
        if ($this->byName !== null) {
            return $this->byName;
        }

        $byName = [];
        foreach ($this->definitions as $definition) {
            $name = $definition->name();

            // With an open registry, two bundles can both claim 'Account'
            // and one would silently win. Fail loudly at boot instead of
            // resolving permissions against whichever one was tagged last.
            if (isset($byName[$name])) {
                throw new \LogicException(sprintf(
                    'Duplicate entity definition for "%s": %s and %s both declare it.',
                    $name,
                    $byName[$name]::class,
                    $definition::class,
                ));
            }

            $byName[$name] = $definition;
        }

        return $this->byName = $byName;
    }
}
