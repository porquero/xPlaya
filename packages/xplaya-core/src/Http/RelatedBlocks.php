<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\FieldDependencyEvaluator;
use Xplaya\Core\Access\Meta\DependencyEffect;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\EnumColor;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FileList;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\RelatedPath;
use Xplaya\Core\Access\UserContext;

/**
 * Arma los bloques de relaciones de un registro (campos Uno a Uno y paneles
 * de registros relacionados) que se muestran debajo del detalle y, cuando la
 * entidad es editable por defecto, también debajo del formulario de edición.
 */
final class RelatedBlocks
{
    private const RELATED_LIMIT = 50;

    /** @var array<string, string> entidad + id => etiqueta, dentro de un mismo request */
    private array $relatedCellLabels = [];

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly FieldDependencyEvaluator $dependencyEvaluator,
        private readonly EntityFormFields $formFields,
        private readonly CurrencySymbols $currencySymbols,
        private readonly RelatedPathValues $relatedValues,
    ) {
    }

    /**
     * Campos Uno a Uno y paneles de registros relacionados en una sola
     * secuencia, ordenada por la posición configurada en layout/relations
     * (las relaciones sin posición quedan al final: primero los campos
     * Uno a Uno, luego los paneles).
     *
     * @param array<string, mixed> $row
     * @return list<array{kind: string, position: ?int, item: array<string, mixed>}>
     */
    public function build(EntityMeta $meta, string $type, string $id, UserContext $actor, array $row): array
    {
        $blocks = [];
        foreach ($this->oneToOneFields($meta, $type, $id, $actor) as $field) {
            $blocks[] = ['kind' => 'field', 'position' => $field['position'], 'item' => $field];
        }
        foreach ($this->relatedSections($meta, $type, $id, $actor, $row) as $section) {
            $blocks[] = ['kind' => 'panel', 'position' => $section['position'], 'item' => $section];
        }

        usort($blocks, static fn (array $a, array $b): int => ($a['position'] ?? PHP_INT_MAX) <=> ($b['position'] ?? PHP_INT_MAX));

        return $blocks;
    }

    private function oneToOneFields(EntityMeta $meta, string $type, string $id, UserContext $actor): array
    {
        $fields = [];
        $lockedRelations = $this->dataAccess->lockedRelations($type, $id, $actor);

        $orderedRelations = array_values($meta->relations);
        usort($orderedRelations, static fn (RelationDefinition $a, RelationDefinition $b): int => ($a->position ?? PHP_INT_MAX) <=> ($b->position ?? PHP_INT_MAX));

        foreach ($orderedRelations as $relation) {
            if ($relation->type !== RelationType::HasOne || !$relation->visible) {
                continue;
            }

            try {
                $result = $this->dataAccess->relate($type, $id, $relation->name, new QueryCriteria(limit: 1), $actor);
            } catch (AccessException) {
                // Mismo criterio que relatedSections(): el lado destino fue
                // borrado sin cascada, se omite el campo en vez de romper
                // toda la página.
                continue;
            } catch (\InvalidArgumentException) {
                // EntityMeta::columnFor() sobre el campo FK, borrado
                // directamente del lado BelongsTo sin borrar la relación -
                // mismo criterio de nuevo.
                continue;
            }

            $targetRow = $result->rows[0] ?? null;
            $label = null;
            $targetId = null;

            if ($targetRow !== null) {
                $targetId = isset($targetRow['id']) ? (string) $targetRow['id'] : null;
                $targetMeta = $this->entities->get($relation->targetEntity);
                $label = RecordLabel::of($targetMeta, $targetRow, '');
                $label = $label === '' ? null : $label;
            }

            $fields[] = [
                'name' => $relation->name,
                'locked' => in_array($relation->name, $lockedRelations, true),
                'targetEntity' => $relation->targetEntity,
                'label' => $label,
                'id' => $label === null ? null : $targetId,
                'position' => $relation->position,
            ];
        }

        return $fields;
    }

    /**
     * Texto de una celda de la tabla compacta de registros relacionados:
     * un campo que apunta a otro registro (relación BelongsTo o Lista con
     * entidad fuente) muestra el nombre de ese registro, y una Lista con
     * catálogo muestra su etiqueta, nunca el valor guardado. Lo que no se
     * puede resolver (sin permiso de lectura, registro borrado) cae al
     * valor crudo.
     *
     * @param array<string, mixed> $targetRow
     */
    private function relatedCell(EntityMeta $targetMeta, string $fieldName, array $targetRow, UserContext $actor): string
    {
        // Campo de un registro relacionado: RelatedPathValues ya lo dejó
        // resuelto (y vacío si quien mira no puede leerlo) en la fila.
        if (RelatedPath::isPath($fieldName)) {
            $resolved = $targetRow[$fieldName] ?? null;

            return is_string($resolved) ? $resolved : '';
        }

        $raw = $targetRow[$fieldName] ?? null;
        if ($raw === null || $raw === '') {
            return '';
        }

        if (is_bool($raw)) {
            return $raw ? 'Sí' : 'No';
        }

        $value = (string) $raw;
        $field = $targetMeta->fieldByLogicalName($fieldName);

        if ($field !== null && $field->type === FieldType::Files) {
            $count = count(FileList::parse($value));

            return $count === 1 ? '1 archivo' : sprintf('%d archivos', $count);
        }

        if ($field !== null && $field->type === FieldType::Decimal) {
            if ((NumberFields::of($targetMeta)[$fieldName] ?? null) !== NumberFields::MONEY) {
                return NumberFields::format($raw);
            }

            $currency = $this->currencySymbols->forRow($targetMeta, $targetRow, $actor)[$fieldName] ?? null;

            $text = NumberFields::format($raw, $currency['symbol'] ?? true);
            $showsCode = isset(NumberFields::currencyFieldOf($targetMeta)[$fieldName])
                && !in_array($fieldName, $targetMeta->layout->smallListCurrencyHidden, true)
                && ($currency['code'] ?? '') !== '';

            return $showsCode ? $text . ' ' . $currency['code'] : $text;
        }

        $parentTypeField = ColumnLinks::parentFields($targetMeta)[$fieldName] ?? null;
        $targetEntity = $parentTypeField === null ? null : (string) ($targetRow[$parentTypeField] ?? '');
        $targetEntity = ColumnLinks::relationFields($targetMeta)[$fieldName] ?? $targetEntity;

        if ($targetEntity === null && $field !== null && $field->type === FieldType::Enum) {
            foreach ($field->enumOptions as $option) {
                if ($option->value === $value) {
                    return $option->label;
                }
            }
            $targetEntity = $field->enumSourceEntity;
        }

        if ($targetEntity === null || !$this->entities->has($targetEntity)) {
            return $value;
        }

        $cacheKey = $targetEntity . "\0" . $value;
        if (!array_key_exists($cacheKey, $this->relatedCellLabels)) {
            try {
                $found = $this->dataAccess->find($targetEntity, $value, $actor);
            } catch (AccessException) {
                $found = null;
            }

            $this->relatedCellLabels[$cacheKey] = $found === null
                ? $value
                : RecordLabel::of($this->entities->get($targetEntity), $found, $value);
        }

        return $this->relatedCellLabels[$cacheKey];
    }

    /**
     * @param array<string, mixed> $targetRow
     *
     * @return array{bg: string, fg: string}|null
     */
    private function cellColor(EntityMeta $targetMeta, string $fieldName, array $targetRow): ?array
    {
        $field = $targetMeta->fieldByLogicalName($fieldName);
        if ($field === null || $field->type !== FieldType::Enum) {
            return null;
        }

        foreach ($field->enumOptions as $option) {
            if ($option->value === (string) ($targetRow[$fieldName] ?? '')) {
                return $option->color === null ? null : ['bg' => $option->color, 'fg' => EnumColor::textColorFor($option->color)];
            }
        }

        return null;
    }

    /**
     * One entry per HasMany relation with no junction table, plus (B004)
     * every admin-declared ManyToMany relation with a dedicated junction
     * table - the two shapes EntityRelationAttachController/
     * EntityRelationDetachController know how to write to.
     * RelationDefinition::$isManaged is what excludes a hardcoded
     * ManyToMany (Task.teams, User.roles/teams, Team.users, Role.users):
     * those stay read-only wherever they already surface today (the
     * "Equipos" audit strip, a dedicated permissions/roles screen), never
     * gaining a second, generic attach/detach panel here. A relation this
     * actor cannot read at all (no access to the target entity) is
     * silently omitted rather than shown empty or erroring the whole page -
     * same "reveal nothing extra" instinct as find()'s 404 above.
     *
     * @return array<int, array{name: string, targetEntity: string, columns: array<int, string>, rows: array<int, array{id: string, cells: array<int, string>}>, total: int, canCreateChild: bool, canEditChild: bool, canDetach: bool, canDeleteChild: bool, showCreateButton: bool, showAttachButton: bool}>
     */
    private function relatedSections(EntityMeta $meta, string $type, string $id, UserContext $actor, array $row): array
    {
        $sections = [];
        $lockedRelations = $this->dataAccess->lockedRelations($type, $id, $actor);

        // Orden configurado en layout/relations (las que no tienen posición
        // quedan al final, en su orden natural) y paneles ocultos omitidos.
        $orderedRelations = array_values($meta->relations);
        usort($orderedRelations, static fn (RelationDefinition $a, RelationDefinition $b): int => ($a->position ?? PHP_INT_MAX) <=> ($b->position ?? PHP_INT_MAX));

        foreach ($orderedRelations as $relation) {
            $isForeignKeyHasMany = $relation->type === RelationType::HasMany && $relation->viaTable === null;
            $isManagedManyToMany = $relation->type === RelationType::ManyToMany && $relation->viaTable !== null && $relation->isManaged;

            if (!$isForeignKeyHasMany && !$isManagedManyToMany) {
                continue;
            }

            if (!$relation->visible) {
                continue;
            }

            try {
                $orderBy = ListSort::pinned(
                    $this->entities->get($relation->targetEntity)->layout->smallListSort,
                    $this->dataAccess->readableFieldNames($relation->targetEntity, $actor),
                );
                $result = $this->dataAccess->relate($type, $id, $relation->name, new QueryCriteria(orderBy: $orderBy, limit: self::RELATED_LIMIT), $actor);
            } catch (AccessException) {
                // Incluye UnknownEntityException (subclase de AccessException) -
                // el lado destino de esta relación fue borrado
                // (SchemaSynchronizer::deleteEntity()) sin cascada a propósito.
                continue;
            } catch (\InvalidArgumentException) {
                // EntityMeta::columnFor() sobre el campo FK que la relación
                // necesita - lo tira cuando ese campo fue borrado directamente
                // (SchemaSynchronizer::deleteField()) sin borrar la
                // relación en sí, la misma decisión "sin cascada". Omitir la
                // sección en vez de romper toda la página, mismo criterio que
                // el caso de arriba.
                continue;
            }

            $targetMeta = $this->entities->get($relation->targetEntity);

            // B041: la tabla compacta ahora muestra TODAS las columnas de
            // $targetMeta->smallListFields (ya resuelto por EntityMeta -
            // ver su docblock: lo que la *Definition de código declaró, o
            // 'name'/'description' filtrado contra los campos reales), en
            // vez de una sola etiqueta armada a partir de listFields[0].
            // Sin ninguna columna configurable (entidad sin 'name' ni
            // 'description', y sin declarar la suya propia) se cae al
            // mismo listFields[0] de siempre, para no dejar la sección
            // completamente en blanco.
            $columns = $targetMeta->smallListFields;
            if ($columns === []) {
                $fallbackField = $targetMeta->layout->listFields[0] ?? null;
                $columns = $fallbackField !== null ? [$fallbackField] : [];
            }

            $linkedColumns = ColumnLinks::resolve($targetMeta, $columns, $targetMeta->layout->smallListLinks);
            $relationFields = ColumnLinks::relationFields($targetMeta);
            $parentFields = ColumnLinks::parentFields($targetMeta);

            // Columnas que son un campo de un registro relacionado: se
            // resuelven una vez para todas las filas.
            $childRows = $this->relatedValues->withValues($targetMeta, $result->rows, $columns, $actor);

            $rows = array_map(
                fn (array $targetRow): array => [
                    'id' => (string) $targetRow['id'],
                    // Where each cell links to: its own record, or the record it points to.
                    'links' => array_map(
                        static function (string $field) use ($linkedColumns, $relationFields, $parentFields, $targetMeta, $targetRow): ?array {
                            if (!($linkedColumns[$field] ?? false)) {
                                return null;
                            }
                            if (isset($relationFields[$field])) {
                                $foreignId = (string) ($targetRow[$field] ?? '');

                                return $foreignId === '' ? null : ['type' => $relationFields[$field], 'id' => $foreignId];
                            }

                            if (isset($parentFields[$field])) {
                                $parentType = (string) ($targetRow[$parentFields[$field]] ?? '');
                                $parentId = (string) ($targetRow[$field] ?? '');

                                return $parentType === '' || $parentId === '' ? null : ['type' => $parentType, 'id' => $parentId];
                            }

                            return ['type' => $targetMeta->name, 'id' => (string) $targetRow['id']];
                        },
                        $columns,
                    ),
                    'label' => RecordLabel::of($targetMeta, $targetRow, (string) $targetRow['id']),
                    // Background and text of the list values that have a color.
                    'colors' => array_map(fn (string $field): ?array => $this->cellColor($targetMeta, $field, $targetRow), $columns),
                    'cells' => array_map(
                        fn (string $field): string => $this->relatedCell($targetMeta, $field, $targetRow, $actor),
                        $columns,
                    ),
                ],
                $childRows,
            );

            // Una dependencia del padre puede dejar esta relación de solo
            // lectura según su estado: el panel sigue visible, pero sin
            // agregar, seleccionar, quitar ni modificar. Solo UX: el
            // servidor lo exige igual (DataAccess::assertRelationUnlocked()).
            $locked = in_array($relation->name, $lockedRelations, true);
            // Con el registro bloqueado tampoco se ofrecen acciones sobre sus
            // relacionados; el aviso del registro ya lo explica.
            $frozen = $locked || $this->dataAccess->isLocked($type, $id, $actor);
            $lockedChildIds = $this->dataAccess->lockedIds($relation->targetEntity, array_column($rows, 'id'));
            $rows = array_map(
                static fn (array $child): array => $child + ['locked' => in_array((string) $child['id'], $lockedChildIds, true)],
                $rows,
            );

            $sections[] = [
                'name' => $relation->name,
                'position' => $relation->position,
                'locked' => $locked,
                'lockedBy' => $locked ? $this->lockCondition($meta, $relation->name, $row, $actor) : null,
                'targetEntity' => $relation->targetEntity,
                'columns' => $columns,
                'columnLabels' => $this->relatedValues->labelsFor($targetMeta, $columns),
                // Pedido de Cristian, con capturas: ancho explícito por
                // columna, configurable en layout/small-list (ver el
                // docblock de Access\Meta\Layout::$smallListColumnWidths) -
                // una columna ausente de este mapa reparte el espacio
                // sobrante proporcionalmente, mismo comportamiento de
                // siempre.
                'columnWidths' => $targetMeta->layout->smallListColumnWidths,
                'rows' => $rows,
                'total' => $result->total,
                // B037: "Nuevo {hijo}" solo tiene sentido para el caso FK
                // (crear un hijo y asociarlo automaticamente es asignarle
                // su propio campo FK, algo que ManyToMany no tiene - ver
                // el docblock de EntityCreatePageController::
                // parentContext()) y solo si el actor puede de verdad
                // crear esa entidad (DataAccess::creatableFieldNames(),
                // mismo criterio "revelar lo minimo" que canCreate en
                // EntityListPageController) - un rol de solo lectura sobre
                // el hijo no ve el boton.
                'canCreateChild' => !$frozen && $isForeignKeyHasMany && $this->dataAccess->creatableFieldNames($relation->targetEntity, $actor) !== [],
                // B041: "Editar" en modal por fila - mismo caso FK que
                // canCreateChild de arriba (editar un hijo en un modal
                // embebido necesita el mismo contexto de padre/relación
                // recíproca que EntityCreatePageController::parentContext()
                // ya exige para crear). A diferencia de canCreateChild, no
                // se filtra por creatableFieldNames acá: un actor sin
                // ningún campo editable igual puede abrir el modal y ver
                // el formulario en solo lectura (mismo comportamiento que
                // la pantalla de edición de página completa) - el enforcement
                // real sigue siendo DataAccess::update().
                'canEditChild' => !$frozen && $isForeignKeyHasMany && $this->dataAccess->canEditAny($relation->targetEntity, $actor),
                // Relacionar / quitar: en el caso FK edita el campo de
                // relación del hijo (permiso de edición sobre el hijo); en
                // Muchos a Muchos edita este registro. Solo UX: el servidor
                // sigue decidiendo.
                'canChangeLinks' => !$frozen && ($isForeignKeyHasMany
                    ? $this->dataAccess->canEditAny($relation->targetEntity, $actor)
                    : $this->dataAccess->editableFieldNames($type, $id, $actor) !== []),
                // B048, pedido de Cristian: "los botones ... son opcionales
                // segun contexto del proceso y relacion padre-hijo" - esto
                // es "mostrar el botón a este actor si nada más lo impide"
                // (RelationDefinition::effectiveShowCreateButton()/
                // effectiveShowAttachButton() resuelven la cadena completa:
                // la excepción de ESTA relación puntual, Admin\SchemaSynchronizer::
                // setRelationButtonLayout(), gana; si no hay ninguna, cae al
                // default GLOBAL de $targetMeta como hijo de cualquier
                // padre, Access\Meta\Layout::$smallListShowCreateButton/
                // $smallListShowAttachButton; si tampoco hay eso, true). Ni
                // uno ni otro es un control de seguridad - la vista/plantilla
                // sigue combinando esto con canCreateChild (el permiso real)
                // para "Nuevo"; el botón "Seleccionar registros relacionados"
                // no tenía ningún permiso propio previo a esto, así que
                // showAttachButton es la ÚNICA condición nueva para él.
                // "Quitar" en una relación FK deja en blanco el campo de
                // relación del hijo; si ese campo es requerido el guardado
                // siempre falla, así que el botón no se ofrece y, con
                // permiso de borrado sobre el hijo, se ofrece "Eliminar".
                // En el caso FK, quitar o eliminar modifica al hijo: un hijo
                // bloqueado no lo admite (en Muchos a Muchos sí).
                'detachEditsChild' => $isForeignKeyHasMany,
                'canDetach' => $isManagedManyToMany || !$this->reciprocalFkIsRequired($targetMeta, $relation, $type),
                'canDeleteChild' => !$frozen && $isForeignKeyHasMany && $this->dataAccess->canDeleteAny($relation->targetEntity, $actor),
                'showCreateButton' => $relation->effectiveShowCreateButton($targetMeta->layout->smallListShowCreateButton ?? true),
                'showAttachButton' => $relation->effectiveShowAttachButton($targetMeta->layout->smallListShowAttachButton ?? true),
                // Grilla editable de los hijos (se activa por relación en
                // layout/relations). Solo en el caso por clave foránea, sin
                // bloqueo y con permiso de editar o crear en el hijo.
                'grid' => $relation->gridEdit && !$frozen && $isForeignKeyHasMany
                    ? $this->gridFor($meta, $relation, $targetMeta, $columns, $result->rows, $type, $id, $actor)
                    : null,
            ];
        }

        return $sections;
    }


    /** Widgets que la grilla sabe editar dentro de una celda. */
    private const GRID_WIDGETS = ['text', 'tel', 'email', 'url', 'number', 'decimal', 'checkbox', 'date', 'month', 'time', 'select', 'relation', 'textarea'];

    /**
     * Datos de la grilla editable de los hijos de una relación: las mismas
     * columnas de la lista compacta, y por cada fila y columna si se puede
     * editar (lo decide la configuración del propio campo y los permisos
     * de quien mira, igual que el formulario del registro) con su widget.
     * Lo que no se puede editar se muestra como texto.
     *
     * @param array<int, string> $columns
     * @param array<int, array<string, mixed>> $childRows
     * @return array<string, mixed>|null
     */
    private function gridFor(EntityMeta $parentMeta, RelationDefinition $relation, EntityMeta $childMeta, array $columns, array $childRows, string $parentType, string $parentId, UserContext $actor): ?array
    {
        $fkField = $this->reciprocalFkFieldOf($childMeta, $relation, $parentType);
        $canCreate = $fkField !== null && $this->dataAccess->creatableFieldNames($relation->targetEntity, $actor) !== [];
        $canEditAny = $this->dataAccess->canEditAny($relation->targetEntity, $actor);
        if ($fkField === null || (!$canCreate && !$canEditAny)) {
            return null;
        }

        // La clave hacia el padre nunca se edita desde la grilla. Si con eso
        // no queda ninguna columna (la lista compacta del hijo solo traía esa
        // clave), se usan las columnas de su lista normal.
        $withoutParent = static fn (array $names): array => array_values(array_filter($names, static fn (string $c): bool => $c !== $fkField));
        // Un campo de un registro relacionado solo se muestra: no entra a la grilla editable.
        $columns = RelatedPath::withoutPaths($withoutParent($columns));
        if ($columns === []) {
            $columns = RelatedPath::withoutPaths($withoutParent($childMeta->layout->listFields));
        }
        if ($columns === []) {
            return null;
        }

        $enumOptions = $this->enumSourceOptions($childMeta, $actor);
        $rows = [];
        foreach ($childRows as $childRow) {
            $childId = (string) $childRow['id'];
            $childLocked = $this->dataAccess->isLocked($relation->targetEntity, $childId, $actor);
            $editable = $childLocked ? [] : $this->dataAccess->editableFieldNames($relation->targetEntity, $childId, $actor);
            $built = [];
            foreach ($this->formFields->build($childMeta, $childRow, [], [], $editable, true, $enumOptions) as $field) {
                $built[$field->name] = $field;
            }
            $cells = [];
            foreach ($columns as $column) {
                $cells[$column] = $this->gridCell($childMeta, $column, $built[$column] ?? null, $this->relatedCell($childMeta, $column, $childRow, $actor))
                    + ['color' => $this->cellColor($childMeta, $column, $childRow)];
            }
            $rows[] = ['id' => $childId, 'cells' => $cells, 'locked' => $childLocked];
        }

        $new = [];
        if ($canCreate) {
            $creatable = $this->dataAccess->creatableFieldNames($relation->targetEntity, $actor);
            $builtNew = [];
            foreach ($this->formFields->build($childMeta, array_merge($this->dataAccess->evaluatedDefaults($relation->targetEntity, $actor), []), [], [], $creatable, false, $enumOptions) as $field) {
                $builtNew[$field->name] = $field;
            }
            foreach ($columns as $column) {
                $new[$column] = $this->gridCell($childMeta, $column, $builtNew[$column] ?? null, '');
            }
        }

        $headers = [];
        foreach ($columns as $column) {
            $headers[$column] = $column;
        }

        return [
            'columns' => $columns,
            'fk' => $fkField,
            'rows' => $rows,
            'new' => $new,
            'canAdd' => $canCreate,
            'canDelete' => $this->dataAccess->canDeleteAny($relation->targetEntity, $actor),
            'saveUrlParams' => ['type' => $parentType, 'id' => $parentId, 'relationName' => $relation->name],
        ];
    }

    /**
     * @return array{editable: bool, widget: string, value: mixed, options: array<int, array{value: string, label: string}>, relationTarget: ?string, required: bool, text: string}
     */
    private function gridCell(EntityMeta $childMeta, string $column, ?EntityFormField $field, string $text): array
    {
        $editable = $field !== null && $field->editable && !$field->locked && in_array($field->widget, self::GRID_WIDGETS, true);
        $definition = $childMeta->fieldByLogicalName($column);
        if ($definition === null || $definition->visibility !== FieldVisibility::Standard) {
            $editable = false;
        }

        return [
            'editable' => $editable,
            'widget' => $field?->widget ?? 'text',
            'value' => $field?->value,
            'options' => $field?->options ?? [],
            'relationTarget' => $field?->relationTarget,
            'required' => $field?->required ?? false,
            'text' => $text,
        ];
    }

    /** Campo del hijo que apunta a este padre por la relación recíproca. */
    private function reciprocalFkFieldOf(EntityMeta $childMeta, RelationDefinition $relation, string $parentType): ?string
    {
        if ($relation->counterpartName !== null) {
            return $relation->counterpartName . 'Id';
        }
        foreach ($childMeta->relations as $candidate) {
            if ($candidate->type === RelationType::BelongsTo && $candidate->targetEntity === $parentType) {
                return $candidate->name . 'Id';
            }
        }

        return null;
    }

    /** @return array<string, array<int, array{value: string, label: string}>> */
    private function enumSourceOptions(EntityMeta $meta, UserContext $actor): array
    {
        $options = [];
        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::Enum || $field->enumSourceEntity === null || !$this->entities->has($field->enumSourceEntity)) {
                continue;
            }
            $targetMeta = $this->entities->get($field->enumSourceEntity);
            $labelField = $targetMeta->layout->listFields[0] ?? 'id';
            try {
                $result = $this->dataAccess->list($field->enumSourceEntity, new QueryCriteria(limit: 200, orderBy: [$labelField => 'asc']), $actor);
            } catch (AccessException) {
                continue;
            }
            $options[$field->logicalName] = array_map(
                static fn (array $row): array => ['value' => (string) $row['id'], 'label' => RecordLabel::of($targetMeta, $row, (string) $row['id'])],
                $result->rows,
            );
        }

        return $options;
    }

    /**
     * Qué condición mantiene bloqueada una relación, para el aviso del
     * panel: la primera regla de solo lectura de esa relación que se cumple
     * con este registro. Etiquetas y valores se resuelven en la plantilla.
     *
     * @param array<string, mixed> $row
     * @return array{field: string, operator: string, values: array<int, string>}|null
     */
    private function lockCondition(EntityMeta $meta, string $relationName, array $row, UserContext $actor): ?array
    {
        foreach ($meta->fieldDependencies as $rule) {
            if ($rule->targetField !== $relationName || $rule->effect !== DependencyEffect::ReadOnly) {
                continue;
            }

            if ($this->dependencyEvaluator->evaluate([$rule], $row)->isReadOnly($relationName)) {
                return [
                    'field' => $rule->controllerField,
                    'operator' => $rule->operator->value,
                    'values' => FormDependencyRules::valueLabels($meta, $rule->controllerField, $rule->values, function (string $entity, string $targetId) use ($actor): ?string {
                        try {
                            $found = $this->dataAccess->find($entity, $targetId, $actor);

                            return $found === null || !$this->entities->has($entity)
                                ? null
                                : RecordLabel::of($this->entities->get($entity), $found, $targetId);
                        } catch (AccessException) {
                            return null;
                        }
                    }),
                ];
            }
        }

        return null;
    }

    /** Whether the child's foreign-key field pointing back at $parentType cannot be left empty. */
    private function reciprocalFkIsRequired(EntityMeta $targetMeta, RelationDefinition $relation, string $parentType): bool
    {
        $belongsToName = $relation->counterpartName;
        if ($belongsToName === null) {
            foreach ($targetMeta->relations as $candidate) {
                if ($candidate->type === RelationType::BelongsTo && $candidate->targetEntity === $parentType) {
                    $belongsToName = $candidate->name;
                    break;
                }
            }
        }
        if ($belongsToName === null) {
            return false;
        }

        $field = $targetMeta->fieldByLogicalName($belongsToName . 'Id');

        return $field !== null && ($field->required || !$field->nullable);
    }
}
