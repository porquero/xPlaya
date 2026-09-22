<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Reads and writes xplaya_entity_formula - one script per entity,
 * evaluated on BOTH create() and update() (B032) - independent of
 * xplaya_entity_definition on purpose: a computed-field script only ever
 * touches fields that already exist, so it needs no "managed"/
 * "customizable" gate and works the same for a pure code entity that was
 * never opened up for customization.
 *
 * Hasta B032 esto guardaba dos scripts separados por evento
 * (formula_on_create/formula_on_update) - pedido en vivo de Cristian:
 * sacar la opcion "al crear" y correr siempre el mismo script sin
 * importar el evento, para no duplicar la misma formula en dos cajas.
 *
 * Lives in Access/Contract for the same reason SchemaGatewayInterface does:
 * Security and Infrastructure cannot depend on each other under
 * deptrac.yaml, so a contract either side needs sits one layer up.
 * CompositeEntityMetaProvider (Schema layer) reads it once per request via
 * findAll() to populate EntityMeta::$formula;
 * Admin\SchemaSynchronizer is the only writer.
 */
interface EntityFormulaGatewayInterface
{
    /**
     * @return array<string, ?string> Keyed by entity name - one query for
     *         every entity that has a row here, never one query per entity
     *         (avoids an N+1 the first time
     *         CompositeEntityMetaProvider::all() runs in a request).
     */
    public function findAll(): array;

    /**
     * Upserts the row for $entityName - null clears the script entirely.
     * Never validates the script itself; that is
     * FormulaEvaluatorInterface::validate()'s job, called by
     * SchemaSynchronizer before this is ever reached.
     */
    public function setFormula(string $entityName, ?string $formula): void;
}
