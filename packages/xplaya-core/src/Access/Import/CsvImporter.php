<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Import;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Exception\FieldValueException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;

/**
 * Loads records from a CSV file through DataAccess, one row at a time, as the
 * person importing: the same permissions, validation, formulas and rules as
 * typing each record by hand. A bad row is reported and skipped; the rest go
 * through (there is no all-or-nothing).
 *
 * Columns are matched to fields by the header text: a field's label or its
 * logical name, ignoring case and accents. A header that matches nothing is
 * left out and listed in the report. An empty cell never overwrites a value.
 *
 * With a key field, each row looks for a record that already has that value
 * and updates it, or creates one when there is none, so loading the same file
 * twice does not duplicate anything. The lookup runs as the person importing:
 * someone who cannot read the existing records would create duplicates, so
 * import with a role that can read and edit them all. Two records with the
 * same key value are an error for that row, never a guess.
 *
 * A "belongs to" column (the record's parent) accepts, besides the id, the
 * folio or the name of the record it points to: the importer looks it up in
 * the target entity as the person importing and uses its id. A value that
 * matches nothing, or more than one record, rejects that row.
 *
 * @api
 */
final class CsvImporter
{
    public const MAX_ROWS = 5000;

    public const MAX_BYTES = 5_000_000;

    /** @var array<string, string> "Target|value" => id found, for the file being loaded */
    private array $linked = [];

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly ?EntityMetaProviderInterface $entities = null,
    ) {
    }

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}
     * @throws \InvalidArgumentException When the file is empty, too big or has too many rows.
     */
    public static function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('El archivo supera el tamaño máximo para importar.');
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        if (trim($content) === '') {
            throw new \InvalidArgumentException('El archivo está vacío.');
        }

        $delimiter = self::delimiterOf($content);
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $content);
        rewind($stream);

        $headers = null;
        $rows = [];
        while (($record = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($record === [null] || $record === []) {
                continue;
            }
            $record = array_map(static fn (?string $cell): string => CsvCell::restore(trim((string) $cell)), $record);
            if ($headers === null) {
                $headers = $record;
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);
                throw new \InvalidArgumentException(sprintf('El archivo tiene más de %d filas; divídelo en partes.', self::MAX_ROWS));
            }
            $rows[] = $record;
        }
        fclose($stream);

        if ($headers === null || $rows === []) {
            throw new \InvalidArgumentException('El archivo no tiene filas para importar (la primera fila son los encabezados).');
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Which field each column loads into: column position => logical name.
     * Only fields the person may fill when creating are offered; a header
     * matching anything else is ignored.
     *
     * @param list<string> $headers
     * @param list<string> $fillable Logical names the actor can write.
     * @param \Closure(string): string $labelOf Visible label of a field.
     * @return array{map: array<int, string>, ignored: list<string>}
     */
    public static function mapColumns(array $headers, array $fillable, \Closure $labelOf): array
    {
        $byName = [];
        foreach ($fillable as $name) {
            $byName[self::normalize($name)] ??= $name;
            $byName[self::normalize($labelOf($name))] ??= $name;
        }

        $map = [];
        $ignored = [];
        $used = [];
        foreach ($headers as $position => $header) {
            $name = $byName[self::normalize($header)] ?? null;
            if ($name === null || isset($used[$name])) {
                if ($header !== '') {
                    $ignored[] = $header;
                }
                continue;
            }
            $used[$name] = true;
            $map[$position] = $name;
        }

        return ['map' => $map, 'ignored' => $ignored];
    }

    /**
     * @param list<list<string>> $rows
     * @param array<int, string> $map Column position => logical field name.
     * @param list<string> $ignoredColumns
     * @param ?string $keyField Logical name that identifies an existing record; null always creates.
     */
    public function run(EntityMeta $meta, array $rows, array $map, array $ignoredColumns, ?string $keyField, UserContext $actor, ?\Closure $labelOf = null): ImportReport
    {
        $report = new ImportReport($ignoredColumns);
        $type = $meta->name;
        $this->linked = [];
        $parents = [];
        foreach ($meta->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo) {
                $parents[$relation->name . 'Id'] = $relation;
            }
        }

        if ($keyField !== null && !in_array($keyField, $map, true)) {
            $report->fail(1, 'El campo que identifica el registro no está entre las columnas del archivo.');

            return $report;
        }

        foreach ($rows as $index => $cells) {
            $number = $index + 2;
            $payload = [];
            try {
                foreach ($map as $position => $name) {
                    $cell = $cells[$position] ?? '';
                    if ($cell === '') {
                        continue;
                    }
                    $definition = $meta->fieldByLogicalName($name);
                    $payload[$name] = match (true) {
                        isset($parents[$name]) => $this->parentIdFor($parents[$name], $cell, $actor),
                        $definition?->enumSourceEntity !== null => $this->linkedIdFor($definition->enumSourceEntity, $cell, $actor),
                        default => $definition === null ? $cell : self::valueFor($definition, $cell),
                    };
                }

                if ($keyField === null) {
                    $this->dataAccess->create($type, $payload, $actor);
                    ++$report->created;
                    continue;
                }

                if (!isset($payload[$keyField])) {
                    $report->fail($number, 'La fila no trae el valor que identifica el registro.');
                    continue;
                }
                $keyValue = $payload[$keyField];
                unset($payload[$keyField]);

                $found = $this->dataAccess->list($type, new QueryCriteria(filters: [$keyField => $keyValue], limit: 2), $actor)->rows;
                if (count($found) > 1) {
                    $report->fail($number, sprintf('Hay más de un registro con "%s"; no se sabe cuál actualizar.', (string) $keyValue));
                } elseif ($found !== []) {
                    $this->dataAccess->update($type, (string) $found[0]['id'], $payload, $actor);
                    ++$report->updated;
                } else {
                    $this->dataAccess->create($type, $payload + [$keyField => $keyValue], $actor);
                    ++$report->created;
                }
            } catch (AccessException|\InvalidArgumentException $e) {
                // The person knows the column by its visible name.
                $report->fail($number, $labelOf !== null && $e instanceof FieldValueException ? $e->messageFor($labelOf($e->field)) : $e->getMessage());
            }
        }

        return $report;
    }

    /**
     * The id of the record a "belongs to" cell points to. The cell may be the
     * id itself, the folio (an autonumber field of the target) or the name
     * that identifies it (its first list column). Without the entity catalog
     * the cell is passed on as typed.
     */
    private function parentIdFor(RelationDefinition $relation, string $cell, UserContext $actor): string
    {
        return $this->linkedIdFor($relation->targetEntity, $cell, $actor);
    }

    /**
     * The same resolution for a list field whose options come from another
     * entity (a currency code in a cell becomes the id of that currency).
     */
    private function linkedIdFor(string $targetEntity, string $cell, UserContext $actor): string
    {
        if ($this->entities === null || !$this->entities->has($targetEntity)) {
            return $cell;
        }

        $key = $targetEntity . '|' . $cell;
        if (isset($this->linked[$key])) {
            return $this->linked[$key];
        }

        try {
            if ($this->dataAccess->find($targetEntity, $cell, $actor) !== null) {
                return $this->linked[$key] = $cell;
            }
        } catch (AccessException) {
            // Not an id this person can read: try the folio or the name.
        }

        $target = $this->entities->get($targetEntity);
        $candidates = [];
        foreach ($target->fields as $field) {
            if ($field->format === FieldFormat::Autonumber) {
                $candidates[] = $field->logicalName;
            }
        }
        if (isset($target->layout->listFields[0])) {
            $candidates[] = $target->layout->listFields[0];
        }
        // The fields the search box looks in (a person's first name, a title)
        // also identify a record when the list order does not put them first.
        $real = array_map(static fn ($f): string => $f->logicalName, $target->fields);
        foreach ($target->searchFields as $searchField) {
            if (in_array($searchField, $real, true)) {
                $candidates[] = $searchField;
            }
        }

        foreach (array_unique($candidates) as $candidate) {
            try {
                $found = $this->dataAccess->list($targetEntity, new QueryCriteria(filters: [$candidate => $cell], limit: 2), $actor)->rows;
            } catch (AccessException) {
                continue;
            }
            if (count($found) > 1) {
                throw new \InvalidArgumentException(sprintf('Hay más de un registro de %s con «%s»; no se sabe a cuál enlazar.', $targetEntity, $cell));
            }
            if ($found !== []) {
                return $this->linked[$key] = (string) $found[0]['id'];
            }
        }

        throw new \InvalidArgumentException(sprintf('No existe un registro de %s con «%s».', $targetEntity, $cell));
    }

    /** The CSV text of a cell turned into what the field stores. */
    public static function valueFor(FieldDefinition $field, string $cell): mixed
    {
        return match ($field->type) {
            FieldType::Bool => self::boolOf($cell),
            FieldType::Int, FieldType::Decimal => self::numberOf($cell),
            FieldType::Date, FieldType::DateTime => self::dateOf($cell, $field->type === FieldType::DateTime),
            FieldType::Enum => self::enumOf($field, $cell),
            default => $cell,
        };
    }

    private static function boolOf(string $cell): bool|string
    {
        return match (self::normalize($cell)) {
            '1', 'si', 'sí', 's', 'true', 'yes', 'y', 'verdadero' => true,
            '0', 'no', 'n', 'false', 'falso' => false,
            default => $cell,
        };
    }

    private static function numberOf(string $cell): string
    {
        $text = str_replace([' ', "\u{00A0}"], '', $cell);
        if (str_contains($text, ',') && str_contains($text, '.')) {
            // The last separator is the decimal one.
            $text = strrpos($text, ',') > strrpos($text, '.')
                ? str_replace(',', '.', str_replace('.', '', $text))
                : str_replace(',', '', $text);
        } elseif (str_contains($text, ',')) {
            $text = str_replace(',', '.', $text);
        }

        return $text;
    }

    /** d-m-Y and d/m/Y (with an optional time) become ISO; anything else is passed on as typed. */
    private static function dateOf(string $cell, bool $withTime): string
    {
        if (preg_match('#^(\d{1,2})[-/](\d{1,2})[-/](\d{4})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$#', $cell, $m) === 1) {
            $date = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            if (!isset($m[4])) {
                return $date;
            }

            return sprintf('%s %02d:%02d:%02d', $date, $m[4], $m[5], $m[6] ?? 0);
        }

        return $cell;
    }

    /** A Lista accepts its code or its visible label. */
    private static function enumOf(FieldDefinition $field, string $cell): string
    {
        foreach ($field->enumOptions as $option) {
            if ($option->value === $cell) {
                return $cell;
            }
        }
        foreach ($field->enumOptions as $option) {
            if (self::normalize($option->label) === self::normalize($cell)) {
                return $option->value;
            }
        }

        return $cell;
    }

    private static function delimiterOf(string $content): string
    {
        $firstLine = strtok($content, "\r\n") ?: '';
        $best = ';';
        $most = 0;
        foreach ([';', ',', "\t"] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $most) {
                $most = $count;
                $best = $candidate;
            }
        }

        return $best;
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $plain = class_exists(\Transliterator::class)
            ? \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC')?->transliterate($text)
            : null;

        return preg_replace('/\s+/u', ' ', $plain ?? $text) ?? $text;
    }
}
