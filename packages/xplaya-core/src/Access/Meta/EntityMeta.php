<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Everything the engine knows about an entity - and the ONLY thing it knows.
 *
 * This is the load-bearing decision of the whole design:
 * ScopeResolver, FieldSecurity, DataAccess and RowMapper depend on this
 * value object and never on whatever produced it. In Phase 1 the producer
 * is a hand-written PHP class per entity (Schema\Definition\*Definition); in
 * Phase 2 it is rows in `entity_definition` / `field_definition` read at
 * runtime. Swapping one for the other changes nothing in the permission
 * engine, because the engine cannot tell the difference - it only ever
 * receives this.
 *
 * That is why the class lives in Contract and carries no behaviour beyond
 * lookups over its own data: anything that needs a database, a container or
 * a class loader to answer would tie the engine back to one particular
 * source, which is precisely what this exists to prevent.
 *
 * The logical (camelCase) / physical (snake_case) split lives in
 * FieldDefinition; columnFor()/logicalNameFor() are the only sanctioned
 * translation between the two.
 */
final class EntityMeta
{
    /**
     * @param string $name Matches entity_type.name, e.g. 'Account'
     * @param string $table Physical table, e.g. 'account'
     * @param bool $supportsOwnScope Whether the entity has an assignedUserId field (ACL 'own')
     * @param bool $supportsTeamScope Whether the entity participates in entity_team (ACL 'team')
     * @param array<int, FieldDefinition> $fields
     * @param array<int, RelationDefinition> $relations
     * @param ?string $formulaOnCreate One script, evaluated by
     *        FormulaEvaluatorInterface before a create() writes this
     *        entity - one "campo: expresión" per line, null when nothing
     *        is configured. Populated by
     *        CompositeEntityMetaProvider from xplaya_entity_formula,
     *        never by EntityDefinition::toMeta() or DbEntityMetaProvider
     *        directly - see that class for why.
     * @param ?string $formulaOnUpdate Same as $formulaOnCreate, for update().
     * @param ?DetailLayout $detailLayout El árbol de filas/celdas que la vista de
     *        detalle y el formulario comparten. Casi nunca se pasa acá directamente:
     *        null (el default) hace que el constructor arme el fallback trivial a
     *        partir de $layout->detailFields (ver DetailLayout::fallbackFrom()), que
     *        es exactamente cómo se ve una entidad sin fila en
     *        xplaya_entity_layout. CompositeEntityMetaProvider es quien reemplaza
     *        esto por el árbol real cuando esa tabla sí tiene una fila para la
     *        entidad.
     */
    public readonly DetailLayout $detailLayout;

    public function __construct(
        public readonly string $name,
        public readonly string $table,
        public readonly bool $supportsOwnScope,
        public readonly bool $supportsTeamScope,
        public readonly array $fields,
        public readonly array $relations,
        public readonly Layout $layout,
        public readonly ?string $formulaOnCreate = null,
        public readonly ?string $formulaOnUpdate = null,
        ?DetailLayout $detailLayout = null,
    ) {
        $this->detailLayout = $detailLayout ?? DetailLayout::fallbackFrom($layout);
    }

    public function fieldByLogicalName(string $logicalName): ?FieldDefinition
    {
        foreach ($this->fields as $field) {
            if ($field->logicalName === $logicalName) {
                return $field;
            }
        }

        return null;
    }

    public function fieldByColumn(string $column): ?FieldDefinition
    {
        foreach ($this->fields as $field) {
            if ($field->column === $column) {
                return $field;
            }
        }

        return null;
    }

    /** Logical (camelCase) name -> physical column. Throws on an unknown field - never passes a name through unchecked. */
    public function columnFor(string $logicalName): string
    {
        return $this->fieldByLogicalName($logicalName)?->column
            ?? throw new \InvalidArgumentException("Unknown field '{$logicalName}' on entity '{$this->name}'");
    }

    /** Physical column -> logical (camelCase) name. Used when turning a raw row into an API-shaped payload. */
    public function logicalNameFor(string $column): string
    {
        return $this->fieldByColumn($column)?->logicalName
            ?? throw new \InvalidArgumentException("Unknown column '{$column}' on entity '{$this->name}'");
    }

    /** @return array<int, FieldDefinition> Fields governed by role_permission_field. Deprecated ones are NOT included. */
    public function securableFields(): array
    {
        return $this->fieldsWithVisibility(FieldVisibility::Standard);
    }

    /** @return array<int, string> */
    public function securableFieldNames(): array
    {
        return array_map(static fn (FieldDefinition $f) => $f->logicalName, $this->securableFields());
    }

    /** @return array<int, FieldDefinition> Always readable, never role-configurable (id, timestamps, audit ids, deleted). */
    public function systemFields(): array
    {
        return $this->fieldsWithVisibility(FieldVisibility::System);
    }

    /** @return array<int, FieldDefinition> Never leave the access layer regardless of role (e.g. passwordHash). */
    public function internalFields(): array
    {
        return $this->fieldsWithVisibility(FieldVisibility::Internal);
    }

    /**
     * Retired fields: the column and its data are still there, but nothing
     * reads or writes them through the engine.
     *
     * @return array<int, FieldDefinition>
     */
    public function deprecatedFields(): array
    {
        return $this->fieldsWithVisibility(FieldVisibility::Deprecated);
    }

    /**
     * Fields holding personal data. Deliberately unrelated to permissions:
     * this list never decides what an actor may read.
     *
     * @return array<int, FieldDefinition>
     */
    public function personalDataFields(): array
    {
        return array_values(array_filter(
            $this->fields,
            static fn (FieldDefinition $f) => $f->isPersonalData,
        ));
    }

    public function relation(string $name): ?RelationDefinition
    {
        foreach ($this->relations as $relation) {
            if ($relation->name === $name) {
                return $relation;
            }
        }

        return null;
    }

    /** @return array<int, FieldDefinition> */
    private function fieldsWithVisibility(FieldVisibility $visibility): array
    {
        return array_values(array_filter(
            $this->fields,
            static fn (FieldDefinition $f) => $f->visibility === $visibility,
        ));
    }
}
