<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Dashboard\ReportPlacement;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Meta\DateDisplayFormat;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\EnumColor;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Meta\TimeDisplayFormat;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\RelatedPath;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Http\ParentLinkOptions;
use Xplaya\Core\Http\ColumnLinks;
use Xplaya\Core\Http\CurrencySymbols;
use Xplaya\Core\Http\ListSort;
use Xplaya\Core\Http\NumberFields;
use Xplaya\Core\Http\RecordLabel;
use Xplaya\Core\Http\RelatedPathValues;
use Xplaya\Core\Http\RecordLockAccess;
use Xplaya\Core\Http\ReportStrips;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type} - the human-facing twin of ListEntitiesController,
 * rendered as an HTML table instead of JSON. Same
 * entity-agnostic shape: one controller, every registered entity, {type}
 * checked against EntityMetaProviderInterface before DataAccess is ever
 * touched.
 *
 * Rows that this actor cannot reach are already gone by the time they get
 * here - DataAccess::list() drops them, it never returns a row with fields
 * masked out for display; the table only ever shows what came back.
 */
#[AsController]
final class EntityListPageController
{
    private const MAX_LIMIT = 200;
    private const DEFAULT_LIMIT = 25;

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
        private readonly SystemSettingsAdministrator $systemSettings,
        private readonly GlobalPermissionResolver $globalPermissions,
        private readonly RecordLockAccess $lockAccess,
        private readonly ReportStrips $reportStrips,
        private readonly CurrencySymbols $currencySymbols,
        private readonly RelatedPathValues $relatedValues,
    ) {
    }

    #[Route(path: '/entities/{type}', name: 'xplaya_entity_list', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, Request $request): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $limit = min(self::MAX_LIMIT, max(1, $request->query->getInt('limit', self::DEFAULT_LIMIT)));
        $offset = max(0, $request->query->getInt('offset', 0));

        // Cuadro de busqueda (debajo del page-title en list.html.twig): 'q'
        // ausente o en blanco es "sin busqueda", nunca "buscar la cadena
        // vacia" - trim() para que un espacio suelto tampoco cuente como
        // termino real.
        // La búsqueda se recuerda por usuario y entidad en una cookie larga:
        // al volver a la lista, incluso días después, sigue puesta. Solo la
        // quita quien la limpia (q presente y vacío); un q ausente la repone.
        $cookieName = 'xplaya_q_' . substr(sha1($actor->userId . '|' . $type), 0, 16);
        $searchGiven = $request->query->has('q');
        $search = trim((string) ($searchGiven ? $request->query->get('q', '') : $request->cookies->get($cookieName, '')));
        $search = $search === '' ? null : $search;

        // Orden y filtros por columna del listado: solo sobre las columnas que
        // el listado ya muestra (nunca un campo cualquiera de la URL), igualdad
        // simple. El resto del acceso sigue siendo el de siempre.
        $sort = (string) $request->query->get('sort', '');
        // Una columna que es un campo de un registro relacionado solo se
        // muestra: no se ordena ni se filtra, porque eso es SQL sobre la
        // tabla propia.
        // Y solo sobre las que el rol puede leer: ordenar o filtrar por un
        // campo oculto lo rechaza DataAccess.
        $ownColumns = array_values(array_intersect(
            RelatedPath::withoutPaths($meta->layout->listFields),
            $this->dataAccess->readableFieldNames($type, $actor),
        ));
        $dir = $request->query->get('dir') === 'desc' ? 'desc' : 'asc';
        // La columna elegida a mano se recuerda en este navegador, igual que
        // la búsqueda; 'sort' vacío la olvida y vuelve el orden fijado.
        $sortCookie = ListSort::cookieName($actor->userId, $type);
        $sortGiven = $request->query->has('sort');
        if (!$sortGiven) {
            [$sort, $dir] = ListSort::remembered((string) $request->cookies->get($sortCookie, ''));
        }
        $sort = in_array($sort, $ownColumns, true) ? $sort : null;
        $order = $sort !== null
            ? [$sort => $dir]
            : ListSort::pinned($meta->layout->listSort, $this->dataAccess->readableFieldNames($type, $actor));
        $filters = [];
        $rawFilters = $request->query->all('f');
        foreach ($ownColumns as $column) {
            $value = $rawFilters[$column] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $filters[$column] = trim($value);
            }
        }

        $result = $this->dataAccess->list($type, new QueryCriteria(
            filters: $filters,
            orderBy: $order,
            limit: $limit,
            offset: $offset,
            search: $search,
        ), $actor);

        $response = new Response($this->twig->render('@XplayaCore/entity/list.html.twig', [
            'type' => $type,
            'reportStrips' => $this->reportStrips->for($type, ReportPlacement::ABOVE_LIST),
            'columns' => $meta->layout->listFields,
            'sortableColumns' => $ownColumns,
            // Pedido de Cristian, con capturas: ancho explícito por
            // columna en % o px, configurable en layout/list (ver el
            // docblock de Access\Meta\Layout::$listColumnWidths) - una
            // columna ausente de este mapa reparte el espacio sobrante
            // proporcionalmente, mismo comportamiento de siempre.
            'columnWidths' => $meta->layout->listColumnWidths,
            'rows' => $this->relatedValues->withValues(
                $meta,
                array_map(fn (array $row): array => $this->summarizeMatrices($meta, $row), $result->rows),
                $meta->layout->listFields,
                $actor,
            ),
            'pathLabels' => $this->relatedValues->labelsFor($meta, $meta->layout->listFields),
            'lockedIds' => $this->dataAccess->lockedIds($type, array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $result->rows)),
            'total' => $result->total,
            'limit' => $limit,
            'offset' => $offset,
            'search' => $search,
            'sort' => $sort,
            'dir' => $dir,
            'filters' => $filters,
            'fieldFormats' => $this->fieldFormats($meta),
            'numberFields' => NumberFields::of($meta),
            'currencySymbols' => $this->currencySymbols->forRows($meta, $result->rows, $actor),
            'currencyFields' => NumberFields::currencyFieldOf($meta),
            'currencyHidden' => $meta->layout->listCurrencyHidden,
            'columnLinks' => ColumnLinks::resolve($meta, $meta->layout->listFields, $meta->layout->listLinks),
            'enumLabels' => $this->enumLabels($meta),
            'enumColors' => $this->enumColors($meta),
            'enumSourceLabels' => $this->enumSourceLabels($meta, $result->rows, $actor),
            'relationLabels' => $this->relationLabels($meta, $result->rows, $actor),
            'fileFields' => $this->fileFieldNames($meta),
            'relationTargets' => $this->relationTargets($meta),
            'dateDisplayValues' => $this->dateDisplayValues($meta, $result->rows),
            // B003: "Nuevo"/"Editar" ya no se muestran siempre - antes el
            // actor recien se enteraba de que no tenia el permiso al
            // enviar. canCreate es preciso (entidad completa, sin fila de
            // por medio, igual que creatableFieldNames()); canEditAny es
            // a proposito solo a nivel de entidad, no fila por fila - ver
            // el docblock de DataAccessInterface::canEditAny().
            'canCreate' => $this->dataAccess->creatableFieldNames($type, $actor) !== [],
            'canEditAny' => $this->dataAccess->canEditAny($type, $actor),
            // (B039) Si true Y el actor puede editar, la fila del listado
            // manda directo a "Editar" en vez de "Ver" - ver el docblock
            // de EntityMeta::$editableByDefault para el mecanismo
            // completo. Sin canEditAny esto no cambia nada: un actor de
            // solo lectura sigue yendo al detalle, que es la única
            // pantalla que le sirve para esa fila.
            'editableByDefault' => $meta->editableByDefault,
            // B031: gate de la columna de casillas + accion masiva
            // "Eliminar" en list.html.twig - mismo criterio que canEditAny
            // ya usa para "Editar" (a nivel de ENTIDAD, sin fila por
            // fila): un rol sin NINGUN acceso de borrado a $type no ve ni
            // la casilla. El borrado real sigue yendo fila por fila a
            // traves de DataAccess::delete() (EntityBulkDeletePageController),
            // que es quien de verdad aplica el alcance own/team por
            // registro - esto solo evita mostrar una UI que terminaria
            // rechazando todo al enviar.
            'canDeleteAny' => $this->dataAccess->canDeleteAny($type, $actor),
            // B033: gate de la acción masiva "Ejecutar fórmula" -
            // reusa canEditAny (misma idea que canDeleteAny arriba: a
            // nivel de ENTIDAD, sin fila por fila) porque la acción real
            // pasa por DataAccess::update() (EntityBulkRunFormulaPageController),
            // que es quien aplica el alcance own/team por registro. La
            // otra mitad del gate es la propia entidad: sin ninguna
            // fórmula configurada (EntityMeta::$formula === null,
            // B032) no hay nada que ejecutar, así que ni se ofrece.
            'canRunFormula' => $meta->formula !== null && $this->dataAccess->canEditAny($type, $actor),
            // B015: gate del link "Exportar" - a diferencia de
            // canCreate/canEditAny/canDeleteAny (ACL de ENTIDAD), este no
            // pregunta nada sobre $type: es el permiso GLOBAL `export`
            // del rol (GlobalPermission::Export), la misma pregunta que
            // EntityExportController vuelve a hacer el mismo antes de
            // servir el CSV - duplicada a proposito para no mostrar un
            // link que el propio controlador de exportacion rechazaria
            // con 403 al hacer clic.
            'canLock' => $this->lockAccess->canLock(),
            'canExport' => $this->globalPermissions->grants($actor, GlobalPermission::Export),
            'canImport' => $this->globalPermissions->grants($actor, GlobalPermission::Import) && $this->dataAccess->creatableFieldNames($type, $actor) !== [],
        ]));

        if ($searchGiven) {
            $response->headers->setCookie(
                $search === null
                    ? Cookie::create($cookieName, null, 1, '/')
                    : Cookie::create($cookieName, $search, new \DateTimeImmutable('+1 year'), '/', null, null, true, false, Cookie::SAMESITE_LAX),
            );
        }

        if ($sortGiven) {
            $response->headers->setCookie(
                $sort === null
                    ? Cookie::create($sortCookie, null, 1, '/')
                    : Cookie::create($sortCookie, $sort . ':' . $dir, new \DateTimeImmutable('+1 year'), '/', null, null, true, false, Cookie::SAMESITE_LAX),
            );
        }

        return $response;
    }

    /**
     * Nombre logico => 'phone'/'email'/'url' para todo campo String con
     * FieldFormat seteado - mismo metodo, casi al caracter, que
     * EntityDetailPageController::fieldFormats() (duplicado a proposito,
     * mismo criterio que relationLabels() entre EntityCreatePageController/
     * EntityEditPageController): entity/list.html.twig lo usa para pintar
     * una celda como link `tel:`/`mailto:`/`http(s)` en vez de texto
     * plano - pedido explicito de Cristian: "En el listado, los campos
     * tipo Link deben ser clickeables tambien" (el detalle ya lo hacia
     * desde antes, el listado no).
     *
     * @return array<string, string>
     */
    private function fieldFormats(EntityMeta $meta): array
    {
        $formats = [];
        foreach ($meta->fields as $field) {
            if ($field->type === FieldType::String && $field->format !== null) {
                $formats[$field->logicalName] = $field->format->value;
            }
        }

        return $formats;
    }

    /**
     * Nombre lógico => (valor crudo => [fondo, texto]) de los valores de
     * Lista que tienen color; la plantilla los pinta como insignia.
     *
     * @return array<string, array<string, array{bg: string, fg: string}>>
     */
    private function enumColors(EntityMeta $meta): array
    {
        $colors = [];
        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::Enum) {
                continue;
            }

            foreach ($field->enumOptions as $option) {
                if ($option->color !== null) {
                    $colors[$field->logicalName][$option->value] = ['bg' => $option->color, 'fg' => EnumColor::textColorFor($option->color)];
                }
            }
        }

        return $colors;
    }

    /**
     * Nombre logico => (valor crudo => etiqueta) para todo campo `Enum`
     * administrado CON catalogo cargado (B007) - mismo metodo, sin ningun
     * cambio, que EntityDetailPageController::enumLabels() (duplicado a
     * proposito, mismo criterio que fieldFormats() de arriba). Pura
     * metadata de $meta, sin I/O - por eso no hace falta $rows para
     * armarlo, a diferencia de enumSourceLabels()/relationLabels() de mas
     * abajo.
     *
     * Bug que este metodo corrige - pedido explicito de Cristian, verbatim:
     * "Sigue el error al mostrar registro en las vistas de listas. Ocurre
     * para campos de entidades foraneas y para campos tipo lista... En la
     * entidad Cliente, el campo origen en la vista detalle se ve el texto
     * 'Campaña digital' pero en la lista se ve el dato 'campana_digital'".
     * entity/list.html.twig nunca tuvo NINGUNA de las tres resoluciones de
     * etiqueta que entity/detail.html.twig ya tenia (enumLabels,
     * enumSourceLabels, relationLabels) - el listado, a diferencia del
     * detalle, jamas paso por B007 en absoluto, mostrando siempre el valor
     * crudo de catalogo ("campana_digital") en vez de su etiqueta.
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
     * Mismo mapa que enumLabels() de arriba (logicalName => valor crudo =>
     * etiqueta), pero para un campo Lista con entidad fuente configurada
     * (B034, FieldDefinition::$enumSourceEntity) - los dos son mutuamente
     * excluyentes por campo, asi que sumar los dos mapas nunca pisa una
     * clave con la otra (ver el mismo comentario en
     * EntityDetailPageController::enumSourceLabels()).
     *
     * A diferencia de la version del detalle (una sola fila, un find() por
     * campo con valor), esta pagina puede traer hasta MAX_LIMIT filas a la
     * vez - resolver campo x fila uno por uno serfa un find() por CELDA.
     * En cambio, se junta el conjunto de valores UNICOS que aparecen en
     * TODAS las filas para cada campo, y se resuelve cada valor unico una
     * sola vez (find() no tiene una variante "traeme estos N ids de un
     * saque" - QueryCriteria::$filters solo hace igualdad simple, ver su
     * docblock) - el costo real es como maximo un find() por (campo,
     * valor distinto), nunca por (campo, fila).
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
     * Campo FK => entidad a la que apunta, para convertir en enlace el nombre
     * del registro foráneo (la etiqueta solo existe si la persona puede leerlo).
     *
     * @return array<string, string>
     */
    private function relationTargets(EntityMeta $meta): array
    {
        $targets = [];
        foreach ($meta->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo) {
                $targets[$relation->name . 'Id'] = $relation->targetEntity;
            }
        }

        return $targets;
    }


    /**
     * Nombre logico del campo FK ("{relacion}Id") => (valor crudo =>
     * etiqueta), para toda relacion `BelongsTo` que alguna fila de $rows
     * tenga con un valor cargado - misma resolucion que
     * EntityDetailPageController::relationLabels(), pero indexada tambien
     * por valor (no solo por campo) porque, a diferencia del detalle, aca
     * CADA FILA puede tener un valor distinto para el mismo campo. Mismo
     * criterio de deduplicacion por valor unico que enumSourceLabels() de
     * arriba - un find() por (relacion, valor distinto), nunca por
     * (relacion, fila).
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
     * B045: mismo metodo, casi al caracter, que
     * EntityDetailPageController::dateDisplayValues() (duplicado a
     * proposito, mismo criterio que fieldFormats()/enumLabels() de mas
     * arriba) - nombre logico => (valor crudo => valor ya formateado) para
     * todo campo Date/Time/DateTime, deduplicado por VALOR UNICO entre
     * TODAS las filas de $rows (mismo mecanismo que enumSourceLabels()/
     * relationLabels(), aunque acá el motivo es consistencia de forma, no
     * costo - formatear una fecha no hace I/O).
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

    /** @return list<string> logical names of the entity's file fields */
    private function fileFieldNames(EntityMeta $meta): array
    {
        $names = [];
        foreach ($meta->fields as $field) {
            if ($field->type === FieldType::File || $field->type === FieldType::Files) {
                $names[] = $field->logicalName;
            }
        }

        return $names;
    }
}
