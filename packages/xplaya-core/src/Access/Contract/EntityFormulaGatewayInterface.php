<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Reads and writes xplaya_entity_formula (docs/19) - one script per entity
 * per event, independent of xplaya_entity_definition on purpose: a
 * computed-field script only ever touches fields that already exist, so it
 * needs no "managed"/"customizable" gate (docs/17, docs/18) and works the
 * same for a pure code entity that was never opened up for customization.
 *
 * Lives in Access/Contract for the same reason SchemaGatewayInterface does:
 * Security and Infrastructure cannot depend on each other under
 * deptrac.yaml, so a contract either side needs sits one layer up.
 * CompositeEntityMetaProvider (Schema layer) reads it once per request via
 * findAll() to populate EntityMeta::$formulaOnCreate/$formulaOnUpdate;
 * Admin\SchemaSynchronizer is the only writer.
 */
interface EntityFormulaGatewayInterface
{
    /**
     * @return array<string, array{formulaOnCreate: ?string, formulaOnUpdate: ?string}>
     *         Keyed by entity name - one query for every entity that has a
     *         row here, never one query per entity (avoids an N+1 the first
     *         time CompositeEntityMetaProvider::all() runs in a request).
     */
    public function findAll(): array;

    /**
     * Upserts the row for $entityName - null clears that event's script
     * without touching the other one. Never validates the script itself;
     * that is FormulaEvaluatorInterface::validate()'s job, called by
     * SchemaSynchronizer before this is ever reached.
     */
    public function setFormulas(string $entityName, ?string $formulaOnCreate, ?string $formulaOnUpdate): void;
}
