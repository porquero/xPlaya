<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Http\ParentLinkOptions;
use Xplaya\Core\Http\ListSort;
use Xplaya\Core\Access\Import\CsvCell;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Meta\DateDisplayFormat;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FileList;
use Xplaya\Core\Access\Contract\FileGatewayInterface;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Meta\TimeDisplayFormat;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Http\NumberFields;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\RecordLabel;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type}/export (B015 - permiso global `export`) - exporta a
 * CSV el mismo conjunto de filas y columnas que EntityListPageController
 * mostrarfa para esta busqueda ('q'), pero SIN el limite de pagina
 * (MAX_LIMIT=200): se recorre todo el resultado en lotes de BATCH_SIZE,
 * nunca una sola consulta sin tope, para no cargar en memoria una tabla
 * entera de una vez.
 *
 * Filas y campos ya vienen filtrados por ACL antes de llegar aca -
 * DataAccess::list() es la misma llamada que usa la pantalla de listado,
 * asi que un actor jamas exporta una fila o columna que no podria ver en
 * pantalla. Lo unico exclusivo de esta pantalla es el permiso GLOBAL
 * `export` (GlobalPermission::Export) - alguien puede tener acceso de
 * Lectura completo a una entidad y aun asi no tener permitido sacar esos
 * datos del sistema como archivo. El chequeo sigue el mismo patron que
 * EntityCreatePageController::applyUserExtras() ya usa para ROLE_ADMIN:
 * Symfony\Component\Security\Core\Exception\AccessDeniedException (no la
 * de Xplaya\Core\Access\Exception), que el kernel convierte solo en 403
 * sin listener adicional.
 *
 * Las columnas exportadas son $meta->layout->listFields, la misma
 * configuracion de layout/list que ya gobierna que ve el actor en la
 * pantalla de listado (Regla de que una vista nueva no reinventa su
 * propia nocion de "que campos mostrar").
 *
 * fieldFormats() de EntityListPageController (telefono/email/url) NO se
 * duplica aca a proposito: en el listado solo decide si el VALOR se pinta
 * como link `tel:`/`mailto:`/`href` - el texto de la celda es identico con
 * o sin formato. Un CSV no tiene links, asi que esa resolucion no aporta
 * nada a exportar.
 */
#[AsController]
final class EntityExportController
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly FileGatewayInterface $files,
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly SystemSettingsAdministrator $systemSettings,
        private readonly GlobalPermissionResolver $globalPermissions,
        private readonly Labels $labels,
    ) {
    }

    #[Route(path: '/entities/{type}/export', name: 'xplaya_entity_export', methods: ['GET'], priority: 10)]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, Request $request): StreamedResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        if (!$this->globalPermissions->grants($actor, GlobalPermission::Export)) {
            throw new AccessDeniedException('No tiene permiso para exportar registros.');
        }

        // Mismo criterio de 'q' que EntityListPageController::__invoke():
        // ausente o en blanco es "sin busqueda", nunca "buscar la cadena
        // vacia".
        $search = trim((string) $request->query->get('q', ''));
        $search = $search === '' ? null : $search;

        // Filas tildadas en el listado ('ids[]'): si llegan, solo se exportan
        // esas (siempre dentro del resultado que el actor ya puede ver);
        // sin ellas se exporta toda la busqueda.
        $selectedIds = null;
        $rawIds = $request->query->all('ids');
        if ($rawIds !== []) {
            $selectedIds = array_fill_keys(array_map('strval', $rawIds), true);
        }

        // Los campos de registros relacionados (rutas) solo se muestran en pantalla.
        $columns = \Xplaya\Core\Access\RelatedPath::withoutPaths($meta->layout->listFields);
        $enumLabels = $this->enumLabels($meta);

        // El mismo orden que se ve en pantalla: el elegido y recordado en
        // este navegador o, sin él, el fijado en el layout.
        $readable = $this->dataAccess->readableFieldNames($type, $actor);
        [$sort, $dir] = ListSort::remembered((string) $request->cookies->get(ListSort::cookieName($actor->userId, $type), ''));
        $order = $sort !== null && in_array($sort, $columns, true) && in_array($sort, $readable, true)
            ? [$sort => $dir]
            : ListSort::pinned($meta->layout->listSort, $readable);

        $response = new StreamedResponse(function () use ($type, $meta, $columns, $enumLabels, $search, $order, $actor, $selectedIds): void {
            $out = fopen('php://output', 'wb');

            // BOM UTF-8: sin esto, Excel en Windows abre el CSV
            // reinterpretando tildes/ñ con la codificacion del sistema en
            // vez de UTF-8, y el archivo se ve con caracteres corruptos.
            fwrite($out, "\xEF\xBB\xBF");

            // Separador ';' a proposito, no ',': Excel en configuracion
            // regional espanol/latinoamericana usa la coma como separador
            // DECIMAL, asi que interpreta un CSV separado por comas como
            // una sola columna - ';' es el separador de facto para CSV en
            // esas configuraciones.
            fputcsv($out, array_map(
                fn (string $column) => CsvCell::neutralize($this->labels->field($type, $column)),
                $columns,
            ), ';');

            $offset = 0;
            $total = null;

            while ($total === null || $offset < $total) {
                $result = $this->dataAccess->list(
                    $type,
                    new QueryCriteria(orderBy: $order, limit: self::BATCH_SIZE, offset: $offset, search: $search),
                    $actor,
                );

                $total = $result->total;

                if ($result->rows === []) {
                    break;
                }

                // enumSourceLabels/relationLabels/dateDisplayValues se
                // resuelven POR LOTE, no una sola vez para todo el
                // resultado: son deduplicados por valor unico DENTRO de
                // las filas que reciben ($rows), asi que recalcularlos por
                // lote es lo que mantiene acotado el costo cuando el
                // resultado completo tiene miles de filas (mismo motivo
                // por el que este controlador pagina en primer lugar).
                $rows = $selectedIds === null
                    ? $result->rows
                    : array_values(array_filter(
                        $result->rows,
                        static fn (array $row): bool => isset($selectedIds[(string) ($row['id'] ?? '')]),
                    ));

                $enumSourceLabels = $this->enumSourceLabels($meta, $rows, $actor);
                $relationLabels = $this->relationLabels($meta, $rows, $actor);
                $dateDisplayValues = $this->dateDisplayValues($meta, $rows);

                foreach ($rows as $row) {
                    $line = [];
                    foreach ($columns as $column) {
                        $cell = $this->displayValue(
                            $column,
                            $this->summarizeMatrices($meta, $this->nameFileLists($meta, $row))[$column] ?? null,
                            $enumLabels,
                            $enumSourceLabels,
                            $relationLabels,
                            $dateDisplayValues,
                        );
                        if (is_string($cell) && $meta->fieldByLogicalName($column)?->type === FieldType::Decimal) {
                            $cell = NumberFields::plain($cell);
                        }
                        $line[] = $cell;
                    }

                    fputcsv($out, array_map(
                        static fn (mixed $cell) => is_string($cell) ? CsvCell::neutralize($cell) : $cell,
                        $line,
                    ), ';');
                }

                $offset += self::BATCH_SIZE;
            }

            fclose($out);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            sprintf('%s-%s.csv', $type, (new \DateTimeImmutable())->format('Y-m-d-His')),
        ));

        return $response;
    }

    /**
     * Misma resolucion de valor que entity/list.html.twig ya aplica celda
     * por celda (enumLabels -> enumSourceLabels -> relationLabels ->
     * dateDisplayValues -> valor crudo), mas los mismos dos casos
     * especiales de boolean que el template resuelve con un badge
     * ("Si"/"No"). Un valor nulo o vacio exporta como celda vacia - a
     * diferencia del "—" que el listado pinta en pantalla, que es
     * puramente un placeholder visual sin sentido en un archivo que otro
     * sistema puede volver a importar.
     *
     * @param array<string, array<string, string>> $enumLabels
     * @param array<string, array<string, string>> $enumSourceLabels
     * @param array<string, array<string, string>> $relationLabels
     * @param array<string, array<string, string>> $dateDisplayValues
     */
    private function displayValue(
        string $column,
        mixed $value,
        array $enumLabels,
        array $enumSourceLabels,
        array $relationLabels,
        array $dateDisplayValues,
    ): string {
        if ($value !== null && $value !== '') {
            if (isset($enumLabels[$column][$value])) {
                $value = $enumLabels[$column][$value];
            } elseif (isset($enumSourceLabels[$column][$value])) {
                $value = $enumSourceLabels[$column][$value];
            } elseif (isset($relationLabels[$column][$value])) {
                $value = $relationLabels[$column][$value];
            } elseif (isset($dateDisplayValues[$column][$value])) {
                $value = $dateDisplayValues[$column][$value];
            }
        }

        return match (true) {
            $value === true => 'Sí',
            $value === false => 'No',
            $value === null => '',
            default => (string) $value,
        };
    }

    /**
     * Duplicado a proposito de EntityListPageController::enumLabels() -
     * mismo criterio de duplicacion entre "vistas" que ya rige en todo el
     * modulo Http\Controller (ver el docblock de
     * SchemaEntityLayoutSmallListPageController): esta pantalla es su
     * propio controlador, no una rama de EntityListPageController.
     *
     * @return array<string, array<string, string>>
     */
    private function enumLabels(EntityMeta $meta): array
    {
        $labels = [];
        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::Enum || $field->enumOptions === []) {
                continue;
            }

            foreach ($field->enumOptions as $option) {
                $labels[$field->logicalName][$option->value] = $option->label;
            }
        }

        return $labels;
    }

    /**
     * Duplicado a proposito de EntityListPageController::enumSourceLabels()
     * - ver el docblock de ese metodo para la razon de deduplicar por
     * valor unico (find() no tiene una variante "traeme estos N ids de un
     * saque").
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, string>>
     */
    private function enumSourceLabels(EntityMeta $meta, array $rows, UserContext $actor): array
    {
        $labels = [];

        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::Enum || $field->enumSourceEntity === null) {
                continue;
            }

            if (!$this->entities->has($field->enumSourceEntity)) {
                continue;
            }

            $values = [];
            foreach ($rows as $row) {
                $value = $row[$field->logicalName] ?? null;
                if ($value !== null && $value !== '') {
                    $values[(string) $value] = true;
                }
            }

            if ($values === []) {
                continue;
            }

            $targetMeta = $this->entities->get($field->enumSourceEntity);
            foreach (array_keys($values) as $value) {
                try {
                    $targetRow = $this->dataAccess->find($field->enumSourceEntity, $value, $actor);
                } catch (AccessException) {
                    continue;
                }

                if ($targetRow === null) {
                    continue;
                }

                $labels[$field->logicalName][$value] = RecordLabel::of($targetMeta, $targetRow, $value);
            }
        }

        return $labels;
    }

    /**
     * Duplicado a proposito de EntityListPageController::relationLabels().
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, string>>
     */
    private function relationLabels(EntityMeta $meta, array $rows, UserContext $actor): array
    {
        $labels = [];

        foreach ($rows as $row) {
            foreach (ParentLinkOptions::labels($meta, $row, $this->entities, $this->dataAccess, $actor) as $idField => $label) {
                $labels[$idField][(string) $row[$idField]] = $label;
            }
        }

        foreach ($meta->relations as $relation) {
            if ($relation->type !== RelationType::BelongsTo) {
                continue;
            }

            $fkField = $relation->name . 'Id';

            $values = [];
            foreach ($rows as $row) {
                $value = $row[$fkField] ?? null;
                if ($value !== null && $value !== '') {
                    $values[(string) $value] = true;
                }
            }

            if ($values === []) {
                continue;
            }

            $targetMeta = $this->entities->get($relation->targetEntity);
            foreach (array_keys($values) as $value) {
                try {
                    $targetRow = $this->dataAccess->find($relation->targetEntity, $value, $actor);
                } catch (AccessException) {
                    continue;
                }

                if ($targetRow === null) {
                    continue;
                }

                $labels[$fkField][$value] = RecordLabel::of($targetMeta, $targetRow, $value);
            }
        }

        return $labels;
    }

    /**
     * Duplicado a proposito de EntityListPageController::dateDisplayValues().
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, string>>
     */
    private function dateDisplayValues(EntityMeta $meta, array $rows): array
    {
        $dateFields = [];
        foreach ($meta->fields as $field) {
            if (in_array($field->type, [FieldType::Date, FieldType::Time, FieldType::DateTime], true)) {
                $dateFields[$field->logicalName] = $field;
            }
        }

        if ($dateFields === []) {
            return [];
        }

        $dateFormat = $this->systemSettings->getDateFormat();
        $timeFormat = $this->systemSettings->getTimeFormat();

        $values = [];
        foreach ($rows as $row) {
            foreach ($dateFields as $logicalName => $field) {
                $raw = $row[$logicalName] ?? null;
                if (!is_string($raw) || $raw === '' || isset($values[$logicalName][$raw])) {
                    continue;
                }

                $values[$logicalName][$raw] = $this->formatDateValue($field, $raw, $dateFormat, $timeFormat);
            }
        }

        return $values;
    }

    private function formatDateValue(FieldDefinition $field, string $raw, DateDisplayFormat $dateFormat, TimeDisplayFormat $timeFormat): string
    {
        return match ($field->type) {
            FieldType::Time => $timeFormat->render($raw) ?? $raw,
            FieldType::Date => ($field->datePrecision ?? DatePrecision::Full) === DatePrecision::MonthYear
                ? ($dateFormat->renderMonthYear($raw) ?? $raw)
                : ($dateFormat->render($raw) ?? $raw),
            FieldType::DateTime => $this->formatDateTimeValue($raw, $dateFormat, $timeFormat),
            default => $raw,
        };
    }

    /**
     * $raw: 'YYYY-MM-DD HH:MM:SS'. Sin espacio (dato corrupto/legado raro)
     * se formatea solo la parte de fecha, en vez de reventar.
     */
    private function formatDateTimeValue(string $raw, DateDisplayFormat $dateFormat, TimeDisplayFormat $timeFormat): string
    {
        $parts = explode(' ', $raw, 2);
        $datePart = $dateFormat->render($parts[0]) ?? $parts[0];

        if (!isset($parts[1])) {
            return $datePart;
        }

        $timePart = $timeFormat->render($parts[1]) ?? $parts[1];

        return $datePart . ' ' . $timePart;
    }

    /**
     * A file value (one or several) exported as the names of its files.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function nameFileLists(EntityMeta $meta, array $row): array
    {
        foreach ($meta->fields as $field) {
            if (in_array($field->type, [FieldType::File, FieldType::Files], true) && isset($row[$field->logicalName])) {
                $names = $this->files->findNames(FileList::parse($row[$field->logicalName]));
                $row[$field->logicalName] = implode(', ', array_column($names, 'originalName')) ?: null;
            }
        }

        return $row;
    }

    /**
     * A matrix value shown in one cell of a list or export: how many rows it has.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function summarizeMatrices(EntityMeta $meta, array $row): array
    {
        foreach ($meta->fields as $field) {
            if ($field->type === FieldType::Matrix && isset($row[$field->logicalName]) && is_array($row[$field->logicalName])) {
                $count = count($row[$field->logicalName]);
                $row[$field->logicalName] = $count === 0 ? null : sprintf('%d %s', $count, $count === 1 ? 'fila' : 'filas');
            }
        }

        return $row;
    }
}
