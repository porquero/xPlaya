<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\DateDisplayFormat;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\DetailLayout;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Meta\TimeDisplayFormat;
use Xplaya\Core\Access\RelatedPath;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;

/**
 * Resuelve, para mostrar, las rutas "relacion.relacion.campo" de un listado,
 * un detalle o un formulario compacto (ver Access\RelatedPath).
 *
 * Cada salto se lee con DataAccess::find() y el actor que mira, así que el
 * acceso es el de siempre: sin permiso de lectura sobre el registro
 * relacionado o sobre el campo final, o con la relación sin valor, la celda
 * queda vacía y no se avisa nada (no hay error ni pista de que algo se
 * ocultó). Cada registro distinto se lee una sola vez por llamada, aunque
 * lo compartan muchas filas.
 */
final class RelatedPathValues
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Labels $labels,
        private readonly SystemSettingsAdministrator $systemSettings,
    ) {
    }

    /**
     * Devuelve las mismas filas con una clave más por cada ruta de $columns
     * que tenga un valor visible, para que una plantilla lea row[ruta] igual
     * que lee un campo propio. Una ruta sin valor visible no deja clave.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, string> $columns Columnas o celdas; las que no son ruta se ignoran
     * @return array<int, array<string, mixed>>
     */
    public function withValues(EntityMeta $meta, array $rows, array $columns, UserContext $actor): array
    {
        $paths = RelatedPath::onlyPaths($columns);
        if ($paths === [] || $rows === []) {
            return $rows;
        }

        $traces = [];
        foreach (array_unique($paths) as $path) {
            try {
                $traces[$path] = RelatedPath::trace($path, $meta, $this->entities);
            } catch (\LogicException) {
                // Una ruta que dejó de ser válida (se borró un campo o una
                // relación) simplemente no se muestra.
            }
        }

        if ($traces === []) {
            return $rows;
        }

        $dateFormat = $this->systemSettings->getDateFormat();
        $timeFormat = $this->systemSettings->getTimeFormat();
        $fetched = [];

        foreach ($rows as $i => $row) {
            foreach ($traces as $path => $trace) {
                $current = $row;

                foreach ($trace['hops'] as $relation) {
                    $id = $current[$relation->name . 'Id'] ?? null;
                    if ($id === null || $id === '' || is_array($id)) {
                        $current = null;
                        break;
                    }

                    $current = $this->fetch($fetched, $relation->targetEntity, (string) $id, $actor);
                    if ($current === null) {
                        break;
                    }
                }

                if ($current === null) {
                    continue;
                }

                $finalMeta = $trace['metas'][array_key_last($trace['metas'])];
                $text = $this->display($finalMeta, $trace['field'], $current[$trace['field']->logicalName] ?? null, $fetched, $actor, $dateFormat, $timeFormat);
                if ($text !== null) {
                    $rows[$i][$path] = $text;
                }
            }
        }

        return $rows;
    }

    /**
     * Las rutas que un layout de detalle tiene como celda de campo.
     *
     * @return array<int, string>
     */
    public function layoutPaths(DetailLayout $layout): array
    {
        $paths = [];
        foreach ($layout->rows as $row) {
            foreach ($row->cells as $cell) {
                if ($cell->type === 'field' && $cell->name !== null && RelatedPath::isPath($cell->name)) {
                    $paths[] = $cell->name;
                }
            }
        }

        return $paths;
    }

    /**
     * Las celdas de ruta del layout de un formulario, como campos de solo
     * lectura (sin widget de entrada: nunca viajan en el envío). Una celda
     * sin valor visible no genera campo y el formulario no la pinta.
     *
     * @param array<string, mixed> $row El registro que se edita
     * @return array<int, EntityFormField>
     */
    public function formFields(EntityMeta $meta, array $row, UserContext $actor): array
    {
        $paths = $this->layoutPaths($meta->detailLayout);
        if ($paths === []) {
            return [];
        }

        $resolved = $this->withValues($meta, [$row], $paths, $actor)[0];
        $fields = [];
        foreach (array_unique($paths) as $path) {
            if (isset($resolved[$path]) && is_string($resolved[$path])) {
                $fields[] = new EntityFormField($path, $this->label($meta, $path), 'text', $resolved[$path], editable: false);
            }
        }

        return $fields;
    }

    /**
     * Etiqueta de la columna o celda: "Relación › Campo", con las etiquetas
     * ya administrables de cada uno. Una ruta que ya no es válida se muestra
     * tal cual está escrita.
     */
    public function label(EntityMeta $meta, string $path): string
    {
        try {
            $trace = RelatedPath::trace($path, $meta, $this->entities);
        } catch (\LogicException) {
            return $path;
        }

        $lastHop = array_key_last($trace['hops']);
        $owner = $lastHop === 0 ? $meta->name : $trace['metas'][$lastHop - 1]->name;
        $finalMeta = $trace['metas'][$lastHop];

        // El campo "name" identifica al registro: se nombra por la relación (el
        // proveedor, el cliente). Cualquier otro campo lleva solo su propia etiqueta.
        if ($trace['field']->logicalName === 'name') {
            return $this->labels->field($owner, $trace['hops'][$lastHop]->name);
        }

        return $this->labels->field($finalMeta->name, $trace['field']->logicalName);
    }

    /**
     * Etiqueta de cada ruta de $columns, para que la plantilla la use en vez
     * de buscar una clave de etiqueta que una ruta no tiene.
     *
     * @param array<int, string> $columns
     * @return array<string, string>
     */
    public function labelsFor(EntityMeta $meta, array $columns): array
    {
        $labels = [];
        foreach (RelatedPath::onlyPaths($columns) as $path) {
            $labels[$path] = $this->label($meta, $path);
        }

        return $labels;
    }

    /**
     * @param array<string, array<string, ?array<string, mixed>>> $fetched
     * @return ?array<string, mixed>
     */
    private function fetch(array &$fetched, string $type, string $id, UserContext $actor): ?array
    {
        if (array_key_exists($id, $fetched[$type] ?? [])) {
            return $fetched[$type][$id];
        }

        try {
            $row = $this->dataAccess->find($type, $id, $actor);
        } catch (AccessException) {
            $row = null;
        }

        return $fetched[$type][$id] = $row;
    }

    /**
     * @param array<string, array<string, ?array<string, mixed>>> $fetched
     */
    private function display(
        EntityMeta $meta,
        FieldDefinition $field,
        mixed $value,
        array &$fetched,
        UserContext $actor,
        DateDisplayFormat $dateFormat,
        TimeDisplayFormat $timeFormat,
    ): ?string {
        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? $this->labels->resolve('Ui.si', 'Sí') : 'No';
        }

        $raw = (string) $value;

        switch ($field->type) {
            case FieldType::File:
            case FieldType::Files:
                return null;

            case FieldType::Enum:
                foreach ($field->enumOptions as $option) {
                    if ($option->value === $raw) {
                        return $option->label;
                    }
                }
                if ($field->enumSourceEntity !== null) {
                    return $this->recordLabel($field->enumSourceEntity, $raw, $fetched, $actor);
                }

                return $raw;

            case FieldType::Date:
                return ($field->datePrecision ?? DatePrecision::Full) === DatePrecision::MonthYear
                    ? ($dateFormat->renderMonthYear($raw) ?? $raw)
                    : ($dateFormat->render($raw) ?? $raw);

            case FieldType::Time:
                return $timeFormat->render($raw) ?? $raw;

            case FieldType::DateTime:
                $parts = explode(' ', $raw, 2);
                $datePart = $dateFormat->render($parts[0]) ?? $parts[0];

                return isset($parts[1]) ? $datePart . ' ' . ($timeFormat->render($parts[1]) ?? $parts[1]) : $datePart;

            case FieldType::Decimal:
                return NumberFields::format($raw);
        }

        // La clave de una relación "pertenece a" se muestra como el nombre del registro.
        if (str_ends_with($field->logicalName, 'Id')) {
            $relation = $meta->relation(substr($field->logicalName, 0, -2));
            if ($relation !== null && $relation->type === RelationType::BelongsTo) {
                return $this->recordLabel($relation->targetEntity, $raw, $fetched, $actor);
            }
        }

        return $raw;
    }

    /**
     * El nombre del registro, o null si quien mira no puede leerlo: nunca se
     * muestra un id crudo que revele que el registro existe.
     *
     * @param array<string, array<string, ?array<string, mixed>>> $fetched
     */
    private function recordLabel(string $type, string $id, array &$fetched, UserContext $actor): ?string
    {
        if (!$this->entities->has($type)) {
            return null;
        }

        $row = $this->fetch($fetched, $type, $id, $actor);

        return $row === null ? null : RecordLabel::of($this->entities->get($type), $row, $id);
    }
}
