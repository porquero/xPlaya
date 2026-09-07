<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Reads and writes xplaya_relation_definition (docs/20) - one row per
 * declared One-to-Many/Many-to-One relationship between two entities.
 * Independent of xplaya_entity_definition on purpose, same reasoning as
 * EntityFormulaGatewayInterface: a relation only ever references entities
 * that already exist, so it needs no "managed"/"customizable" gate of its
 * own beyond what Admin\SchemaSynchronizer::createRelation() already
 * checks before writing.
 *
 * Lives in Access/Contract for the same reason SchemaGatewayInterface and
 * EntityFormulaGatewayInterface do: Security and Infrastructure cannot
 * depend on each other under deptrac.yaml, so a contract either side needs
 * sits one layer up. CompositeEntityMetaProvider (Schema layer) reads it
 * once per request via findAll() to populate EntityMeta::$relations for
 * DB-defined relations; Admin\SchemaSynchronizer is the only writer.
 */
interface RelationGatewayInterface
{
    /**
     * @return list<array{manyEntity: string, oneEntity: string, belongsToName: string, hasManyName: string, fkColumn: string}>
     *         One query for every relation ever declared, never one query
     *         per entity (same N+1 concern EntityFormulaGatewayInterface::
     *         findAll() already documents for CompositeEntityMetaProvider::all()).
     */
    public function findAll(): array;

    /**
     * Whether a relation already exists between these two entities, in
     * EITHER direction - docs/20's "un relación por par de entidades"
     * decision is about the unordered pair, not the ordered
     * (manyEntity, oneEntity) columns, so this checks both orderings.
     */
    public function existsBetween(string $entityA, string $entityB): bool;

    /**
     * Inserts the relation row. Never validates that $manyEntity/$oneEntity
     * exist, that the names don't collide with an existing field or
     * relation, or that $fkColumn is free - that is
     * Admin\SchemaSynchronizer::createRelation()'s job, called before this
     * is ever reached, in the same division of responsibility as
     * SchemaGatewayInterface::insertFieldDefinition().
     */
    public function insert(
        string $id,
        string $manyEntity,
        string $oneEntity,
        string $belongsToName,
        string $hasManyName,
        string $fkColumn,
    ): void;
}
