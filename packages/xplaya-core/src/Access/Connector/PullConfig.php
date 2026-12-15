<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/**
 * How a scheduled read from another system becomes records here: when it
 * runs, where the list of items is inside the answer, which entity receives
 * them, which field holds the other system's id (so a second pass updates
 * instead of duplicating), and which value of each item goes into which field.
 *
 * Paths are dotted ("data.tickets", "prioridad.codigo"); an empty items path
 * means the answer itself is the list.
 */
final class PullConfig
{
    public const MAX_PAGES_LIMIT = 100;

    public const DEFAULT_MAX_PAGES = 20;

    private const RE_PATH = '/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/';

    private const RE_NAME = '/^[A-Za-z][A-Za-z0-9]{0,59}$/';

    private const RE_PARAM = '/^[A-Za-z0-9_.\-\[\]]{1,60}$/';

    /**
     * @param list<array{field: string, path: string, valueMap: array<string, string>}> $mapping
     */
    public function __construct(
        public readonly string $schedule,
        public readonly string $itemsPath,
        public readonly string $entity,
        public readonly string $externalIdField,
        public readonly string $externalIdPath,
        public readonly array $mapping,
        public readonly ?string $sinceParam = null,
        public readonly ?string $pageParam = null,
        public readonly int $maxPages = self::DEFAULT_MAX_PAGES,
    ) {
    }

    /**
     * Reads the JSON an administrator typed. The shape is checked here; that
     * the entity and its fields exist, and that the schedule is a valid
     * timetable, is checked by whoever knows them.
     *
     * @param list<string> $problems
     */
    public static function fromJson(string $json, array &$problems): ?self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || array_is_list($data)) {
            $problems[] = 'La configuración de lectura debe ser un objeto JSON.';

            return null;
        }

        $before = count($problems);
        $text = static fn (string $key): string => is_string($data[$key] ?? null) ? trim($data[$key]) : '';

        $schedule = $text('schedule');
        if ($schedule === '') {
            $problems[] = 'Falta "schedule" (cinco campos, por ejemplo "*/5 * * * *").';
        }

        $itemsPath = $text('itemsPath');
        if ($itemsPath !== '' && preg_match(self::RE_PATH, $itemsPath) !== 1) {
            $problems[] = '"itemsPath" debe ser una ruta con puntos (por ejemplo "data.tickets") o estar vacío.';
        }

        $entity = $text('entity');
        if (preg_match(self::RE_NAME, $entity) !== 1) {
            $problems[] = 'Falta "entity", el nombre de la entidad que recibe los registros.';
        }

        $idField = $text('externalIdField');
        if (preg_match(self::RE_NAME, $idField) !== 1) {
            $problems[] = 'Falta "externalIdField", el campo donde se guarda el identificador del otro sistema.';
        }

        $idPath = $text('externalIdPath');
        if (preg_match(self::RE_PATH, $idPath) !== 1) {
            $problems[] = 'Falta "externalIdPath", la ruta del identificador dentro de cada elemento.';
        }

        $mapping = [];
        $seen = [];
        $rawMapping = $data['mapping'] ?? null;
        if (!is_array($rawMapping) || !array_is_list($rawMapping) || $rawMapping === []) {
            $problems[] = '"mapping" debe ser una lista con al menos un campo.';
        } else {
            foreach ($rawMapping as $i => $line) {
                $field = is_array($line) && is_string($line['field'] ?? null) ? trim($line['field']) : '';
                $path = is_array($line) && is_string($line['path'] ?? null) ? trim($line['path']) : '';
                if (preg_match(self::RE_NAME, $field) !== 1 || preg_match(self::RE_PATH, $path) !== 1) {
                    $problems[] = sprintf('mapping[%d]: cada línea necesita "field" y "path" válidos.', $i);
                    continue;
                }
                if (isset($seen[$field]) || $field === $idField) {
                    $problems[] = sprintf('mapping[%d]: el campo "%s" está repetido o es el del identificador externo (ese se llena solo).', $i, $field);
                    continue;
                }
                $seen[$field] = true;

                $valueMap = [];
                $rawMap = $line['valueMap'] ?? [];
                if (!is_array($rawMap)) {
                    $problems[] = sprintf('mapping[%d]: "valueMap" debe ser un objeto de código a valor.', $i);
                } else {
                    foreach ($rawMap as $from => $to) {
                        if (!is_scalar($to) || is_bool($to)) {
                            $problems[] = sprintf('mapping[%d]: "valueMap" solo admite textos o números como valor.', $i);
                            break;
                        }
                        $valueMap[(string) $from] = (string) $to;
                    }
                }
                $mapping[] = ['field' => $field, 'path' => $path, 'valueMap' => $valueMap];
            }
        }

        $since = $text('sinceParam');
        $page = $text('pageParam');
        foreach (['sinceParam' => $since, 'pageParam' => $page] as $key => $value) {
            if ($value !== '' && preg_match(self::RE_PARAM, $value) !== 1) {
                $problems[] = sprintf('"%s" no es un nombre de parámetro de URL válido.', $key);
            }
        }

        $maxPages = $data['maxPages'] ?? self::DEFAULT_MAX_PAGES;
        if (!is_int($maxPages) || $maxPages < 1 || $maxPages > self::MAX_PAGES_LIMIT) {
            $problems[] = sprintf('"maxPages" debe ser un entero entre 1 y %d.', self::MAX_PAGES_LIMIT);
            $maxPages = self::DEFAULT_MAX_PAGES;
        }
        if ($maxPages > 1 && $page === '') {
            // Without a page parameter there is only ever one page to read.
            $maxPages = 1;
        }

        if (count($problems) > $before) {
            return null;
        }

        return new self($schedule, $itemsPath, $entity, $idField, $idPath, $mapping, $since !== '' ? $since : null, $page !== '' ? $page : null, $maxPages);
    }

    public function toJson(): string
    {
        $data = [
            'schedule' => $this->schedule,
            'itemsPath' => $this->itemsPath,
            'entity' => $this->entity,
            'externalIdField' => $this->externalIdField,
            'externalIdPath' => $this->externalIdPath,
            'mapping' => array_map(
                static fn (array $m): array => ['field' => $m['field'], 'path' => $m['path']] + ($m['valueMap'] === [] ? [] : ['valueMap' => $m['valueMap']]),
                $this->mapping,
            ),
        ];
        if ($this->sinceParam !== null) {
            $data['sinceParam'] = $this->sinceParam;
        }
        if ($this->pageParam !== null) {
            $data['pageParam'] = $this->pageParam;
            $data['maxPages'] = $this->maxPages;
        }

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
