<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldEnumOption;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\MatrixValue;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * Turns an entity's detailFields into the list of inputs the create/edit
 * templates render.
 *
 * Used to be deliberately optimistic about who may edit what (leaving
 * FieldSecurity entirely to the write path) - that was walked back
 * after a real report: an editable-looking input for a field the actor
 * cannot edit gets submitted whether or not its value changed, and
 * DataAccess::update()'s FieldNotAllowedException then refuses the WHOLE
 * save, not just that field. $editableFields (from
 * DataAccess::editableFieldNames()/creatableFieldNames(), computed by the
 * controller - this class still does no I/O) now decides
 * EntityFormField::$editable per field, so the template can render a
 * read-only field as a non-submitting display instead of a live input.
 *
 * A field this actor cannot even READ is skipped entirely on an edit form
 * - DataAccess::find() already left it out of $currentValues, detected
 * here via array_key_exists() - but only when $recordExists is true: a
 * blank create form legitimately has no $currentValues yet for ANY field,
 * readable or not, so that check would hide everything if applied there.
 *
 * System/Internal/Deprecated fields are always skipped: RowMapper's
 * isSecurable() only ever treats Standard fields as editable, so id,
 * createdAt, passwordHash and friends have no business in a form.
 */
final class EntityFormFields
{
    public function __construct(
        private readonly Labels $labels,
    ) {
    }

    /**
     * @param array<string, mixed> $currentValues Logical name => value, as returned by DataAccess::find(), or [] for a new record
     * @param array<int, array{id: string, name: string}> $assignableUsers Candidates for the assignedUserId select; empty falls back to a plain text input
     * @param array<string, string> $relationLabels FK field logical name => pre-resolved display text for its current value - see EntityFormField's docblock
     * @param array<int, string> $editableFields From DataAccess::editableFieldNames()/creatableFieldNames() - a field not in here renders read-only
     * @param bool $recordExists false for the blank create form, where an absent $currentValues key means "nothing typed yet", not "cannot read"
     * @param array<string, array<int, array{value: string, label: string}>> $enumSourceOptions Field logical name => live options (B034, FieldDefinition::$enumSourceEntity), pre-resolved by the controller against the current actor - same reasoning as $assignableUsers; a field not in here (or mapped to []) falls back to a plain text input, same degradation as an Enum with an empty static catalog
     * @param array<int, string> $lockedFields (B037) Logical name of a 'relation' field to render
     *        LOCKED (EntityFormField::$locked) - see that property's docblock. Only ever the one FK
     *        field EntityCreatePageController prefilled from a parent's "Nuevo {hijo}" button; empty
     *        everywhere else (the normal create/edit forms). A name in here for a field that is not a
     *        BelongsTo-backed 'relation' widget is simply never consulted - the branch below that
     *        reads it only runs inside the 'relation' case.
     * @param array<int, array{value: string, label: string}> $parentTypes Entities offered for a polymorphic parent
     *        (ParentLinkOptions::types()); with [] the type and id columns render as two plain fields
     * @return array<int, EntityFormField>
     */
    public function build(
        EntityMeta $meta,
        array $currentValues,
        array $assignableUsers,
        array $relationLabels = [],
        array $editableFields = [],
        bool $recordExists = false,
        array $enumSourceOptions = [],
        array $lockedFields = [],
        array $parentTypes = [],
    ): array {
        $fields = [];
        $belongsToTargetsByFkField = $this->belongsToTargetsByFkField($meta);
        $currencyFields = NumberFields::currencyFieldOf($meta);
        $hiddenCurrency = $this->hiddenCurrencyInLayout($meta);

        // Un campo de botones de acción no se edita en el formulario: lo fija
        // una regla y se responde con los botones del detalle.
        $actionFields = [];
        foreach ($meta->fields as $candidate) {
            if ($candidate->matrixActions) {
                $actionFields[] = $candidate->logicalName;
            }
        }

        // A polymorphic parent is ONE control: its two columns collapse into the id field.
        $parentLinks = $this->parentLinks($meta, $currentValues, $parentTypes, $recordExists);
        $names = $this->fieldNamesInLayoutOrder($meta);
        foreach ($parentLinks as $idField => $typeField) {
            $names = array_map(static fn (string $name): string => $name === $typeField ? $idField : $name, $names);
        }

        foreach (array_values(array_unique($names)) as $logicalName) {
            $field = $meta->fieldByLogicalName($logicalName);

            if ($field === null || $field->visibility !== FieldVisibility::Standard) {
                continue;
            }

            if (in_array($logicalName, $actionFields, true)) {
                continue;
            }

            if ($recordExists && !array_key_exists($logicalName, $currentValues)) {
                // Unreadable for this actor on this row
                // - not merely absent, since toPayload() always includes
                // a readable field's key even when its value is null.
                continue;
            }

            $editable = in_array($logicalName, $editableFields, true);

            // A field this actor cannot EDIT has nothing useful to show on
            // a brand new record - it will always be empty, so it is
            // skipped entirely rather than rendered read-only. On an
            // existing record it still carries a real value worth
            // displaying, just not changing.
            if (!$editable && !$recordExists) {
                continue;
            }

            $value = $currentValues[$logicalName] ?? null;
            $label = $this->labels->field($meta->name, $logicalName);

            if (isset($parentLinks[$logicalName])) {
                $typeField = $parentLinks[$logicalName];
                $bothEditable = $editable && in_array($typeField, $editableFields, true);
                if (!$bothEditable && !$recordExists) {
                    continue;
                }
                $type = (string) ($currentValues[$typeField] ?? '');
                $fields[] = new EntityFormField(
                    $logicalName,
                    $label,
                    'parentLink',
                    $value,
                    $parentTypes,
                    relationTarget: $type !== '' ? $type : null,
                    relationLabel: $relationLabels[$logicalName] ?? null,
                    editable: $bothEditable,
                    helpText: $field->helpText,
                    required: $field->required || ($meta->fieldByLogicalName($typeField)?->required ?? false),
                );
                continue;
            }

            // assignedUserId gets the same special treatment here as in
            // DataAccess (own-scope inheritance, assertMayAssign): it is
            // the one Standard field the UI knows the meaning of well
            // enough to offer a real picker for, rather than a raw id box.
            if ($logicalName === 'assignedUserId' && $assignableUsers !== []) {
                $options = array_map(
                    static fn (array $user): array => ['value' => $user['id'], 'label' => $user['name']],
                    $assignableUsers,
                );
                $fields[] = new EntityFormField($logicalName, $label, 'select', $value, $options, editable: $editable, helpText: $field->helpText, required: $field->required);
                continue;
            }

            // A field named "{relation}Id" for a BelongsTo relation
            // (admin-created, or one of EntityRegistry's own
            // hardcoded ones, e.g. Contact.account) gets the search-modal
            // picker instead of a raw id text box. Checked
            // before the generic FieldType::Id => 'text' fallback below,
            // which stays exactly as-is for a plain FK-shaped field that
            // is not actually tied to a declared relation.
            if (isset($belongsToTargetsByFkField[$logicalName])) {
                $fields[] = new EntityFormField(
                    $logicalName,
                    $label,
                    'relation',
                    $value,
                    relationTarget: $belongsToTargetsByFkField[$logicalName],
                    relationLabel: $relationLabels[$logicalName] ?? null,
                    editable: $editable,
                    locked: in_array($logicalName, $lockedFields, true),
                    helpText: $field->helpText, required: $field->required,
                );
                continue;
            }

            // Un String con FieldFormat (Teléfono/Correo/Link) se resuelve
            // antes del match genérico de más abajo, que no distingue entre
            // los distintos String - FieldFormat es ortogonal a FieldType,
            // no un caso más de él (ver el enum). B035: un Link elige,
            // además, el widget nativo según su LinkTemplate - un Link sin
            // plantilla (fila sembrada antes de B035) se trata como
            // LinkTemplate::Url, mismo comportamiento que ya tenía bajo el
            // nombre "Web".
            if ($field->type === FieldType::String && $field->format !== null) {
                // El folio lo pone el sistema al crear: no se pide en el alta, y después solo se muestra.
                if ($field->format === FieldFormat::Autonumber && !$recordExists) {
                    continue;
                }
                $widget = match ($field->format) {
                    FieldFormat::Autonumber => 'text',
                    FieldFormat::Phone => 'tel',
                    FieldFormat::Email => 'email',
                    FieldFormat::Location => 'location',
                    FieldFormat::Link => match ($field->linkTemplate ?? LinkTemplate::Url) {
                        LinkTemplate::Mailto => 'email',
                        LinkTemplate::Tel, LinkTemplate::Whatsapp => 'tel',
                        LinkTemplate::Url => 'url',
                    },
                };
                $fields[] = new EntityFormField($logicalName, $label, $widget, $value, editable: $editable, helpText: $field->helpText, required: $field->required);
                continue;
            }

            // Un Enum con entidad fuente configurada (B034,
            // FieldDefinition::$enumSourceEntity) se resuelve ANTES que el
            // catálogo estático de abajo - los dos son mutuamente
            // excluyentes (ver ese docblock), así que en la práctica nunca
            // compiten por el mismo campo, pero el orden importa igual si
            // alguna vez dejan de serlo. $enumSourceOptions ya viene
            // resuelto por el controlador (mismo patrón que
            // $assignableUsers) - esta clase sigue sin hacer ningún I/O
            // propio. Sin ninguna opción todavía (actor sin Read sobre la
            // entidad fuente, o esa entidad sin registros) cae al mismo
            // `match` de abajo que cualquier otro Enum sin catálogo -
            // degradación idéntica a assignedUserId sin candidatos.
            if ($field->type === FieldType::Enum && $field->enumSourceEntity !== null && ($enumSourceOptions[$logicalName] ?? []) !== []) {
                $fields[] = new EntityFormField($logicalName, $label, 'select', $value, $enumSourceOptions[$logicalName], editable: $editable, helpText: $field->helpText, required: $field->required);
                continue;
            }

            // Un Enum administrado CON catálogo cargado (B007,
            // FieldDefinition::$enumOptions) se resuelve antes del match
            // genérico de más abajo, mismo motivo que String+FieldFormat:
            // es un `<select>` real, con las mismas opciones
            // {value, label} que ya usa assignedUserId más arriba. Un Enum
            // sin ningún valor cargado todavía (o uno hardcodeado en
            // código - Task.status, User.userType, que nunca puebla
            // $enumOptions) cae al `match` de abajo, que lo sigue tratando
            // como texto libre - degradación idéntica a la de
            // assignedUserId cuando $assignableUsers viene vacío.
            if ($field->type === FieldType::Enum && $field->enumOptions !== []) {
                $options = array_map(
                    static fn (FieldEnumOption $o): array => ['value' => $o->value, 'label' => $o->label],
                    $field->enumOptions,
                );
                $fields[] = new EntityFormField($logicalName, $label, 'select', $value, $options, editable: $editable, helpText: $field->helpText, required: $field->required);
                continue;
            }

            if ($field->type === FieldType::Matrix) {
                $columns = array_map(
                    static fn (MatrixColumn $c): array => ['value' => $c->name, 'label' => $c->label, 'type' => $c->type->value],
                    $field->matrixColumns,
                );
                $fields[] = new EntityFormField($logicalName, $label, 'matrix', MatrixValue::decode($value), $columns, editable: $editable, helpText: $field->helpText, required: $field->required);
                continue;
            }

            $widget = match ($field->type) {
                FieldType::Text => 'textarea',
                FieldType::Int => 'number',
                // Decimal stays a string end to end (RowMapper::cast()) -
                // a number input would let the browser coerce it to a
                // float and quietly round money.
                FieldType::Decimal => 'decimal',
                FieldType::Bool => 'checkbox',
                FieldType::DateTime => 'datetime',
                // B045: un Date elige su widget nativo segun
                // FieldDefinition::$datePrecision - 'month'
                // (<input type="month">) solo para "Solo mes y ano",
                // 'date' (<input type="date">) para "Fecha completa" y
                // para cualquier Date sembrado antes de B045 (null se
                // trata como Full, igual que un Link sin plantilla se
                // trata como LinkTemplate::Url).
                FieldType::Date => ($field->datePrecision ?? DatePrecision::Full) === DatePrecision::MonthYear ? 'month' : 'date',
                FieldType::Time => 'time',
                FieldType::Matrix => 'matrix',
                FieldType::File => 'file',
                FieldType::Files => 'files',
                // Enum sin catálogo cargado (o hardcodeado en código, ver
                // el comentario de arriba) cae acá, igual que antes.
                FieldType::Enum, FieldType::String, FieldType::Id => 'text',
            };

            // B045: un <input type="month"> exige su value en 'YYYY-MM'
            // (sin dia) - la columna sigue guardando 'YYYY-MM-DD' (dia
            // siempre "01", ver Admin\SchemaSynchronizer::addField()), asi
            // que el dia se recorta SOLO aca, para este widget puntual -
            // el valor que payloadFromForm() manda de vuelta al guardar
            // hace el camino inverso (le vuelve a agregar "-01").
            if ($widget === 'month' && is_string($value) && strlen($value) >= 7) {
                $value = substr($value, 0, 7);
            }

            if ($widget === 'decimal' && is_string($value)) {
                $value = NumberFields::plain($value);
            }

            $currencyField = $widget === 'decimal' ? ($currencyFields[$logicalName] ?? null) : null;

            $fields[] = new EntityFormField(
                $logicalName,
                $label,
                $widget,
                $value,
                editable: $editable,
                helpText: $field->helpText,
                required: $field->required,
                currencyField: $currencyField,
                currencyShown: $currencyField !== null && !isset($hiddenCurrency[$logicalName]),
            );
        }

        return $fields;
    }

    /**
     * Id field => type field of every polymorphic parent this form can offer as one control.
     *
     * @param array<string, mixed> $currentValues
     * @param array<int, array{value: string, label: string}> $parentTypes
     * @return array<string, string>
     */
    private function parentLinks(EntityMeta $meta, array $currentValues, array $parentTypes, bool $recordExists): array
    {
        if ($parentTypes === []) {
            return [];
        }

        $links = [];
        foreach (ParentLinkOptions::relationNames($meta) as $name) {
            $idField = $name . 'Id';
            $typeField = $name . 'Type';
            if ($meta->fieldByLogicalName($idField) === null || $meta->fieldByLogicalName($typeField) === null) {
                continue;
            }
            // An unreadable column keeps the separate, filtered fields.
            if ($recordExists && (!array_key_exists($idField, $currentValues) || !array_key_exists($typeField, $currentValues))) {
                continue;
            }
            $links[$idField] = $typeField;
        }

        return $links;
    }

    /**
     * Nombres de campo, en el orden del árbol de filas/celdas
     * (Access\Meta\DetailLayout) - fila por fila, celda por celda,
     * separadores omitidos. Reemplaza a meta.layout.detailFields como
     * fuente del orden: el árbol es lo que un administrador organizó
     * arrastrando campos, y build() tiene que construir un EntityFormField
     * para cada uno de esos campos, no solo para los de la lista plana
     * original - de lo contrario un campo agregado al layout después de
     * migrarlo nunca aparecería en el formulario aunque sí en el árbol.
     *
     * @return array<int, string>
     */
    private function fieldNamesInLayoutOrder(EntityMeta $meta): array
    {
        $names = [];
        $currencyFields = NumberFields::currencyFieldOf($meta);
        foreach ($meta->detailLayout->rows as $row) {
            foreach ($row->cells as $cell) {
                if ($cell->name !== null && !$cell->isReport() && !\Xplaya\Core\Access\RelatedPath::isPath($cell->name)) {
                    $names[] = $cell->name;
                    // El selector de moneda viaja con su monto: se arma aunque no tenga celda propia.
                    $selector = $currencyFields[$cell->name] ?? null;
                    if ($selector !== null && !$cell->hideCurrency) {
                        $names[] = $selector;
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @return array<string, true> montos cuyo selector de moneda el layout oculta */
    private function hiddenCurrencyInLayout(EntityMeta $meta): array
    {
        $hidden = [];
        foreach ($meta->detailLayout->rows as $row) {
            foreach ($row->cells as $cell) {
                if ($cell->name !== null && $cell->hideCurrency) {
                    $hidden[$cell->name] = true;
                }
            }
        }

        return $hidden;
    }

    /** @return array<string, string> FK field logical name ("{relation}Id") => target entity, for every BelongsTo relation on $meta. */
    private function belongsToTargetsByFkField(EntityMeta $meta): array
    {
        $map = [];
        foreach ($meta->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo) {
                $map[$relation->name . 'Id'] = $relation->targetEntity;
            }
        }

        return $map;
    }
}
