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

    /**
     * Descarta cualquier memoizacion interna de all() (docs/10 bug fix): un
     * implementador que cachea su resultado - los tres de hoy lo hacen, ver
     * sus propios docblocks - tiene que reconstruirlo la proxima vez que se
     * lo pidan. Existe en ESTA interfaz, angosta a proposito para
     * ScopeResolver/FieldSecurity/DataAccess (ver el docblock de la
     * interfaz), porque quien necesita invalidar tras una escritura no es
     * el motor - es Admin\SchemaSynchronizer y el handler asincrono de
     * Infrastructure que aplica el backfill de un cambio de tipo de campo -
     * y este ultimo, por regla de deptrac, solo puede importar Access, nunca
     * Schema. Ponerla aca es lo que le permite hacerlo sin cruzar esa
     * frontera. El motor nunca la llama; que esta en su contrato no cambia
     * en nada lo que YA hace con el.
     */
    public function invalidate(): void;
}
