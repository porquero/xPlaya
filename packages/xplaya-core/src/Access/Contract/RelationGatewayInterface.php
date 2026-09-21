<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Reads and writes xplaya_relation_definition - one row per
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
     * @return list<array{manyEntity: string, oneEntity: string, belongsToName: string, hasManyName: string, fkColumn: ?string, relationType: string, viaTable: ?string}>
     *         One query for every relation ever declared, never one query
     *         per entity (same N+1 concern EntityFormulaGatewayInterface::
     *         findAll() already documents for CompositeEntityMetaProvider::all()).
     *         relationType is 'ManyToOne' (insert()'s only shape until B004:
     *         many_entity gets a BelongsTo field, one_entity gets a HasMany,
     *         fkColumn is set, viaTable is null) or 'ManyToMany'
     *         (insertManyToMany()'s shape: both entities get a ManyToMany
     *         relation named for their own side, fkColumn is null, viaTable
     *         is the dedicated junction table's logical name). For a
     *         'ManyToOne' row belongsToName/manyEntity keep their original
     *         meaning (the BelongsTo side); for a 'ManyToMany' row they hold
     *         "the first entity of the pair" and "its own relation name" -
     *         the pair is unordered, same as existsBetween()/findBetween()
     *         already treat it.
     */
    public function findAll(): array;

    /**
     * Whether a relation already exists between these two entities, in
     * EITHER direction - the "un relación por par de entidades" rule
     * is about the unordered pair, not the ordered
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

    /**
     * Inserts a ManyToMany relation row (B004) - relationType='ManyToMany',
     * fkColumn=NULL, viaTable=$viaTable. $entityA/$relationNameOnA and
     * $entityB/$relationNameOnB are symmetric: each entity gets a
     * ManyToMany RelationDefinition named for its own side, pointing at the
     * other entity, both sharing the same dedicated junction table. Same
     * division of responsibility as insert(): every validation
     * (self-relation, existsBetween(), name collisions, the junction
     * table's own DDL) is Admin\SchemaSynchronizer::createManyToManyRelation()'s
     * job, done before this is ever reached.
     */
    public function insertManyToMany(
        string $id,
        string $entityA,
        string $relationNameOnA,
        string $entityB,
        string $relationNameOnB,
        string $viaTable,
    ): void;

    /**
     * Same pair lookup as existsBetween(), but returns the row instead of
     * a boolean - Admin\SchemaSynchronizer::deleteRelation()
     * needs the id to soft-delete, and the caller may know the pair in
     * either order (a delete requested from either entity's detail page).
     *
     * @return array{id: string, manyEntity: string, oneEntity: string, belongsToName: string, hasManyName: string, fkColumn: string}|null
     */
    public function findBetween(string $entityA, string $entityB): ?array;

    /**
     * Soft-deletes the relation (CLAUDE.md regla 9) - never touches the
     * FK column addField()/provisionField() created, nor its
     * field_definition row (decisión de Cristian: la relación se
     * borra, el campo queda como un campo normal).
     */
    public function delete(string $id): void;
}
