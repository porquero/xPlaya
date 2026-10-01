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
     *         relationType is 'ManyToOne' (insert()'s shape: many_entity
     *         gets a BelongsTo field, one_entity gets a HasMany, fkColumn is
     *         set, viaTable is null), 'ManyToMany' (insertManyToMany()'s
     *         shape: both entities get a ManyToMany relation named for
     *         their own side, fkColumn is null, viaTable is the dedicated
     *         junction table's logical name), or 'OneToOne' (B005,
     *         insertOneToOne()'s shape: many_entity gets a BelongsTo field
     *         exactly like 'ManyToOne', one_entity gets a HasOne instead of
     *         a HasMany, fkColumn is set AND carries a UNIQUE constraint,
     *         viaTable is null). For a 'ManyToOne'/'OneToOne' row
     *         belongsToName/manyEntity keep their original meaning (the
     *         BelongsTo side); for a 'ManyToMany' row they hold "the first
     *         entity of the pair" and "its own relation name" - the pair is
     *         unordered, same as findBetween()/findByName() already treat
     *         it.
     */
    public function findAll(): array;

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
     * (name collisions, the junction table's own DDL) is
     * Admin\SchemaSynchronizer::createManyToManyRelation()'s job, done
     * before this is ever reached.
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
     * Inserts a OneToOne relation row (B005) - relationType='OneToOne',
     * fkColumn=$fkColumn (NOT NULL, unlike ManyToMany - this shape DOES
     * have a physical FK column, exactly like insert()'s ManyToOne shape,
     * with a UNIQUE constraint on it that
     * Admin\SchemaSynchronizer::createOneToOneRelation() adds separately
     * via SchemaGatewayInterface::addUniqueKey()), viaTable=NULL.
     * $manyEntity/$oneEntity/$belongsToName/$hasOneName keep the exact
     * same meaning insert() already gives them (the "many" side is the
     * one that physically carries the FK column) - "many" here is a name
     * inherited from the ManyToOne shape, not a claim that this relation
     * actually allows more than one row: the UNIQUE constraint is what
     * makes it a OneToOne instead of a ManyToOne, not this method's
     * parameter names.
     */
    public function insertOneToOne(
        string $id,
        string $manyEntity,
        string $oneEntity,
        string $belongsToName,
        string $hasOneName,
        string $fkColumn,
    ): void;

    /**
     * Row lookup for an UNORDERED pair of entities, en cualquier orden -
     * no distingue cuál es el lado "muchos": útil solo cuando, como en
     * createRelation()/createManyToManyRelation() antes de B005, se sabe
     * que a lo sumo una relación puede existir entre ese par. Con
     * relaciones múltiples entre el mismo par ya permitidas (B005), esto
     * devuelve LA PRIMERA que encuentre si hay más de una - úsese
     * findByName() en cualquier caso donde eso importe.
     *
     * @return array{id: string, manyEntity: string, oneEntity: string, belongsToName: string, hasManyName: string, fkColumn: string}|null
     */
    public function findBetween(string $entityA, string $entityB): ?array;

    /**
     * Encuentra la relación de $entity llamada $relationName - vista desde
     * $entity, sin importar si $entity es el lado many_entity/belongs_to_name
     * (BelongsTo, o cualquiera de los dos lados de un ManyToMany) o el lado
     * one_entity/has_many_name (HasMany, o el otro lado de un ManyToMany).
     * B005: la búsqueda que Admin\SchemaSynchronizer::deleteRelation()
     * necesita una vez que el PAR de entidades deja de identificar una
     * única relación (self-relations, relaciones múltiples entre el mismo
     * par) - a diferencia de findBetween(), nunca es ambigua, porque un
     * nombre de relación es único dentro del meta de una misma entidad
     * (createRelation()/createManyToManyRelation() ya lo garantizan al
     * crearla).
     *
     * @return array{id: string, manyEntity: string, oneEntity: string, belongsToName: string, hasManyName: string, fkColumn: ?string}|null
     */
    public function findByName(string $entity, string $relationName): ?array;

    /**
     * Soft-deletes the relation (CLAUDE.md regla 9) - never touches the
     * FK column addField()/provisionField() created, nor its
     * field_definition row (decisión de Cristian: la relación se
     * borra, el campo queda como un campo normal).
     */
    public function delete(string $id): void;
}
