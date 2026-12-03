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
 *
 * @api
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
     * @param ?string $formula One script, evaluated by
     *        FormulaEvaluatorInterface before BOTH a create() and an
     *        update() write this entity - one "campo: expresión" por
     *        line, null when nothing is configured. Hasta B032 había un
     *        script separado por evento (formulaOnCreate/formulaOnUpdate);
     *        ahora es uno solo, corre siempre, sin importar el evento.
     *        Populated by CompositeEntityMetaProvider from
     *        xplaya_entity_formula, never by EntityDefinition::toMeta() or
     *        DbEntityMetaProvider directly - see that class for why.
     * @param ?DetailLayout $detailLayout El árbol de filas/celdas que la vista de
     *        detalle y el formulario comparten. Casi nunca se pasa acá directamente:
     *        null (el default) hace que el constructor arme el fallback trivial a
     *        partir de $layout->detailFields (ver DetailLayout::fallbackFrom()), que
     *        es exactamente cómo se ve una entidad sin fila en
     *        xplaya_entity_layout. CompositeEntityMetaProvider es quien reemplaza
     *        esto por el árbol real cuando esa tabla sí tiene una fila para la
     *        entidad.
     * @param ?array<int, string> $searchFields Nombres logicos que el cuadro de
     *        busqueda de EntityListPageController compara contra el termino
     *        (DataAccess::buildSearchColumns() descarta en silencio el que la
     *        entidad no tenga, o que el actor no pueda leer). null (el default)
     *        cae en self::DEFAULT_SEARCH_FIELDS - el mismo default fijo que regia
     *        antes de que esto fuera configurable, asi que una entidad que nunca
     *        declaro nada propio (EntityDefinition::searchFields(), o una entidad
     *        de negocio creada desde el Entity Manager) sigue viendose igual.
     *        Una entidad SIN ninguno de esos campos (Label: labelKey/locale/label,
     *        ningun name/description/firstName/lastName) necesita declarar los
     *        suyos - ver LabelDefinition::searchFields() - o el cuadro de busqueda
     *        queda en silencio sin comparar contra ninguna columna real.
     * @param ?DetailLayout $smallDetailLayout (B041) El árbol compacto del
     *        modal de crear/editar un hijo desde la vista de un padre -
     *        mismo mecanismo que $detailLayout de arriba, resuelto por
     *        CompositeEntityMetaProvider desde xplaya_entity_small_detail_layout
     *        cuando esa tabla tiene fila para la entidad. null (el default)
     *        arma el fallback trivial (DetailLayout::fallbackFromFieldNames())
     *        a partir de $layout->smallDetailFields, o si eso también es
     *        null, de self::DEFAULT_SMALL_FIELDS filtrado contra $fields -
     *        pedido explícito de Cristian: "por defecto usar campos name y
     *        description".
     * @param bool $editableByDefault (B039) Si true, el listado de esta entidad
     *        manda directo a "Editar" en vez de "Ver" al hacer click en un
     *        registro (EntityListPageController::__invoke(), entity/list.html.twig) -
     *        siempre que el actor tenga canEditAny, igual criterio que ya usa
     *        el lápiz de "Editar" (B003): sin permiso de edición, cae al
     *        detalle de siempre. Para una entidad de código
     *        (Schema\Definition\*Definition) es EntityDefinition::editableByDefault()
     *        quien decide - Label es el ejemplo, una fila ahí es una
     *        traducción, no hay nada que "ver" que "editar" no muestre ya.
     *        Para una entidad del Entity Manager, CompositeEntityMetaProvider
     *        la resuelve desde xplaya_entity_definition.edit_by_default vía
     *        DbEntityMetaProvider - a diferencia de $detailLayout/$smallDetailLayout
     *        de arriba, esto no necesita ningún fallback: default false,
     *        directo, sin cálculo.
     * @param array<int, FieldDependency> $fieldDependencies Reglas "este campo
     *        solo se muestra / es obligatorio cuando aquel campo tiene tal
     *        valor". Las puebla CompositeEntityMetaProvider desde
     *        xplaya_field_dependency, igual que fórmulas y layouts; las aplica
     *        DataAccess al guardar. Va al final del constructor por el mismo
     *        motivo posicional que los demás parámetros nuevos.
     * @param bool $recordsHistory Si true (el valor por defecto), crear,
     *        modificar y borrar un registro de esta entidad deja una entrada
     *        en su historial de actividad. Una entidad de catálogo sin
     *        interés para quien audita (traducciones, monedas, parámetros)
     *        lo apaga. Va al final del constructor por el mismo motivo
     *        posicional que los demás parámetros nuevos.
     */
    public readonly DetailLayout $detailLayout;

    /** @var array<int, string> */
    public readonly array $searchFields;

    public readonly DetailLayout $smallDetailLayout;

    /**
     * (B041) Nombres logicos, en orden, para la tabla compacta de esta
     * entidad cuando aparece como HIJO en la vista de un padre
     * (EntityDetailPageController::relatedSections()) - resuelto acá
     * mismo desde $layout->smallListFields (si la *Definition de código
     * lo declaró) o, si no, desde self::DEFAULT_SMALL_FIELDS filtrado
     * contra $fields, EXACTAMENTE con el mismo espíritu que
     * DEFAULT_SEARCH_FIELDS ya usa para el cuadro de búsqueda - "una
     * entidad que nunca declaró nada propio sigue viendo un default
     * razonable". A diferencia de $searchFields, acá SÍ se filtra contra
     * los campos reales en este mismo constructor (no en el punto de
     * consumo) porque, a diferencia del cuadro de búsqueda, esto no
     * depende del actor - es pura forma, así que resolverlo una sola vez
     * acá alcanza y sobra.
     *
     * @var array<int, string>
     */
    public readonly array $smallListFields;

    /** Mismo default que regia, fijo, antes de que esto fuera declarable por entidad. */
    public const DEFAULT_SEARCH_FIELDS = ['name', 'description', 'firstName', 'lastName'];

    /**
     * (B041) Pedido de Cristian, verbatim, ante la pregunta de qué mostrar
     * cuando una entidad no configuró layout/smallList ni layout/smallDetail:
     * "Por defecto usar campos name y description". Se filtra siempre
     * contra los campos reales de la entidad (ver $smallListFields/
     * $smallDetailLayout de arriba) - una entidad sin 'name' ni
     * 'description' (Label, o cualquier entidad de negocio que nunca los
     * declaró) simplemente no gana nada de este default, ni un error: el
     * mismo "descartar en silencio lo que no exista" que ya rige para
     * DEFAULT_SEARCH_FIELDS.
     */
    public const DEFAULT_SMALL_FIELDS = ['name', 'description'];

    public function __construct(
        public readonly string $name,
        public readonly string $table,
        public readonly bool $supportsOwnScope,
        public readonly bool $supportsTeamScope,
        public readonly array $fields,
        public readonly array $relations,
        public readonly Layout $layout,
        public readonly ?string $formula = null,
        ?DetailLayout $detailLayout = null,
        ?array $searchFields = null,
        ?DetailLayout $smallDetailLayout = null,
        public readonly bool $editableByDefault = false,
        public readonly array $fieldDependencies = [],
        public readonly bool $recordsHistory = true,
    ) {
        $this->detailLayout = $detailLayout ?? DetailLayout::fallbackFrom($layout);
        $this->searchFields = $searchFields ?? self::DEFAULT_SEARCH_FIELDS;

        $knownFieldNames = array_map(static fn (FieldDefinition $f): string => $f->logicalName, $fields);
        $defaultSmallFields = array_values(array_intersect(self::DEFAULT_SMALL_FIELDS, $knownFieldNames));

        // El formulario compacto por defecto también debe poder guardarse:
        // un campo requerido sin valor de respaldo que no esté a la vista
        // haría fallar siempre el alta desde el panel del padre.
        $requiredSmallFields = [];
        foreach ($fields as $f) {
            if ($f->required
                && $f->requiredDefault === null
                && $f->defaultExpression === null
                && !$f->readOnly
                && $f->visibility === FieldVisibility::Standard
                && !in_array($f->logicalName, $defaultSmallFields, true)
            ) {
                $requiredSmallFields[] = $f->logicalName;
            }
        }
        $defaultSmallDetailFields = array_merge($defaultSmallFields, $requiredSmallFields);

        $this->smallListFields = $layout->smallListFields ?? $defaultSmallFields;
        $this->smallDetailLayout = $smallDetailLayout
            ?? DetailLayout::fallbackFromFieldNames($layout->smallDetailFields ?? $defaultSmallDetailFields, DetailLayout::DEFAULT_SMALL_FIELDS_PER_ROW);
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
