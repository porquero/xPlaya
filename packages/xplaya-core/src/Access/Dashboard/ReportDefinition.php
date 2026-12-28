<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

use Xplaya\Core\Access\Query\AggregateBucket;
use Xplaya\Core\Access\Query\AggregateCriteria;
use Xplaya\Core\Access\Query\AggregateMeasure;
use Xplaya\Core\Access\Query\DateGranularity;
use Xplaya\Core\Access\Query\MeasureFunction;

/**
 * What a report shows, stored as JSON. Names are logical (camelCase) field
 * names of the report's entity. It only describes: whether the actor may read
 * those fields is decided when the report runs.
 *
 * @api
 */
final class ReportDefinition
{
    public const FORMATS = ['number', 'currency', 'percent'];

    /** Steps a breakdown may go down after the first grouping. */
    public const MAX_LEVELS = 3;

    /**
     * @param list<AggregateMeasure> $measures Empty for a list.
     * @param array<string, mixed> $filters Field => value (list = one of).
     * @param int $limit Groups kept before "others"; for a list, the rows shown.
     * @param string $format How a measure is written when it has no format of its own: number, currency (base currency) or percent.
     * @param array<string, string> $measureFormats Alias of a measure => its own format.
     * @param list<ReportLevel> $levels The groupings a breakdown goes through after $groupBy, in order.
     * @param list<string> $columns For a list, the fields shown as columns, in order; empty uses the entity's list columns.
     */
    public function __construct(
        public readonly ChartType $chart,
        public readonly array $measures = [],
        public readonly ?string $groupBy = null,
        public readonly ?DateGranularity $groupGranularity = null,
        public readonly ?string $seriesBy = null,
        public readonly ?DateGranularity $seriesGranularity = null,
        public readonly array $filters = [],
        public readonly ?string $periodField = null,
        public readonly int $limit = 12,
        public readonly string $format = 'number',
        public readonly array $measureFormats = [],
        public readonly array $levels = [],
        public readonly array $columns = [],
    ) {
    }

    /** How the measure with this alias is written. */
    public function formatOf(string $alias): string
    {
        return $this->measureFormats[$alias] ?? $this->format;
    }

    /**
     * The same report with every condition on a date field turned into the days
     * it stands for today. What is not a date condition stays as written.
     *
     * @param list<string> $dateFields
     */
    public function resolvingDates(array $dateFields, \DateTimeImmutable $today): self
    {
        $resolve = static function (array $filters) use ($dateFields, $today): array {
            foreach ($filters as $field => $value) {
                if (!in_array($field, $dateFields, true)) {
                    continue;
                }
                $ranges = array_map(static fn (mixed $one) => DateConditions::parse((string) $one, $today), array_values((array) $value));
                if ($ranges !== [] && !in_array(null, $ranges, true)) {
                    $filters[$field] = $ranges;
                }
            }

            return $filters;
        };

        return new self(
            $this->chart,
            array_map(static fn (AggregateMeasure $m): AggregateMeasure => new AggregateMeasure(
                $m->alias,
                $m->function,
                $m->field,
                $resolve($m->filters),
                $resolve($m->denominatorFilters),
                $m->fromField,
            ), $this->measures),
            $this->groupBy,
            $this->groupGranularity,
            $this->seriesBy,
            $this->seriesGranularity,
            $resolve($this->filters),
            $this->periodField,
            $this->limit,
            $this->format,
            $this->measureFormats,
            $this->levels,
            $this->columns,
        );
    }

    /** How many groupings a breakdown goes through, the first one included. */
    public function depth(): int
    {
        return $this->groupBy === null ? 0 : 1 + count($this->levels);
    }

    /**
     * The same report one step into a breakdown: after choosing the groups in
     * `$path` (one value per step already taken), what is grouped is the next
     * level and the groups chosen so far become buckets to stay inside.
     *
     * @param list<string> $path
     * @return array{0: self, 1: list<AggregateBucket>}
     * @throws \InvalidArgumentException When the path goes deeper than the report has levels.
     */
    public function atPath(array $path): array
    {
        if ($path === []) {
            return [$this, []];
        }

        $buckets = $this->bucketsFor($path);
        if (count($path) >= $this->depth()) {
            throw new \InvalidArgumentException('El desglose no tiene tantos niveles.');
        }

        $steps = [new ReportLevel((string) $this->groupBy, $this->groupGranularity), ...$this->levels];
        $next = $steps[count($path)];

        return [new self(
            $this->chart,
            $this->measures,
            $next->field,
            $next->granularity,
            $this->seriesBy,
            $this->seriesGranularity,
            $this->filters,
            $this->periodField,
            $this->limit,
            $this->format,
            $this->measureFormats,
            $this->levels,
            $this->columns,
        ), $buckets];
    }

    /**
     * The groups chosen so far as buckets. A path as long as the breakdown picks
     * a last group: what is behind it are records, not another grouping.
     *
     * @param list<string> $path
     * @return list<AggregateBucket>
     * @throws \InvalidArgumentException When the path is longer than the breakdown.
     */
    public function bucketsFor(array $path): array
    {
        if ($path !== [] && ($this->groupBy === null || count($path) > $this->depth())) {
            throw new \InvalidArgumentException('El desglose no tiene tantos niveles.');
        }

        $steps = [new ReportLevel((string) $this->groupBy, $this->groupGranularity), ...$this->levels];
        $buckets = [];
        foreach (array_values($path) as $i => $value) {
            $buckets[] = new AggregateBucket($steps[$i]->field, $steps[$i]->granularity, $value);
        }

        return $buckets;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'chart' => $this->chart->value,
            'measures' => array_map(static fn (AggregateMeasure $m): array => [
                'alias' => $m->alias,
                'function' => $m->function->value,
                'field' => $m->field,
                'fromField' => $m->fromField,
                'filters' => $m->filters,
                'denominatorFilters' => $m->denominatorFilters,
            ], $this->measures),
            'groupBy' => $this->groupBy,
            'groupGranularity' => $this->groupGranularity?->value,
            'seriesBy' => $this->seriesBy,
            'seriesGranularity' => $this->seriesGranularity?->value,
            'filters' => $this->filters,
            'periodField' => $this->periodField,
            'limit' => $this->limit,
            'format' => $this->format,
            'measureFormats' => $this->measureFormats,
            'levels' => array_map(static fn (ReportLevel $l): array => ['field' => $l->field, 'granularity' => $l->granularity?->value], $this->levels),
            'columns' => $this->columns,
        ];
    }

    /**
     * @param array<string, mixed> $data As produced by toArray(), or as a form posts it.
     * @throws \InvalidArgumentException When the chart or a function is not one of the known ones.
     */
    public static function fromArray(array $data): self
    {
        $chart = ChartType::tryFrom((string) ($data['chart'] ?? ''))
            ?? throw new \InvalidArgumentException(sprintf('Tipo de gráfico desconocido: "%s".', (string) ($data['chart'] ?? '')));

        $measures = [];
        foreach ((array) ($data['measures'] ?? []) as $measure) {
            $measure = (array) $measure;
            $function = MeasureFunction::tryFrom((string) ($measure['function'] ?? ''))
                ?? throw new \InvalidArgumentException(sprintf('Función de medida desconocida: "%s".', (string) ($measure['function'] ?? '')));
            $field = $measure['field'] ?? null;
            $measures[] = new AggregateMeasure(
                (string) ($measure['alias'] ?? ''),
                $function,
                $field === null || $field === '' ? null : (string) $field,
                (array) ($measure['filters'] ?? []),
                (array) ($measure['denominatorFilters'] ?? []),
                ($measure['fromField'] ?? '') === '' ? null : (string) $measure['fromField'],
            );
        }

        return new self(
            $chart,
            $measures,
            self::textOrNull($data['groupBy'] ?? null),
            DateGranularity::tryFrom((string) ($data['groupGranularity'] ?? '')),
            self::textOrNull($data['seriesBy'] ?? null),
            DateGranularity::tryFrom((string) ($data['seriesGranularity'] ?? '')),
            (array) ($data['filters'] ?? []),
            self::textOrNull($data['periodField'] ?? null),
            (int) ($data['limit'] ?? 12),
            (string) ($data['format'] ?? 'number'),
            array_map('strval', (array) ($data['measureFormats'] ?? [])),
            self::levelsFrom((array) ($data['levels'] ?? [])),
            array_values(array_unique(array_filter(array_map(static fn ($c): string => trim((string) $c), (array) ($data['columns'] ?? [])), static fn (string $c): bool => $c !== ''))),
        );
    }

    /**
     * @param array<int, mixed> $stored
     * @return list<ReportLevel>
     */
    private static function levelsFrom(array $stored): array
    {
        $levels = [];
        foreach ($stored as $level) {
            $level = (array) $level;
            $field = self::textOrNull($level['field'] ?? null);
            if ($field !== null) {
                $levels[] = new ReportLevel($field, DateGranularity::tryFrom((string) ($level['granularity'] ?? '')));
            }
        }

        return $levels;
    }

    /** The aggregate this report asks for, for a period (both ends included, 'Y-m-d'). */
    /** @param list<AggregateBucket> $buckets Groups already chosen in a breakdown. */
    public function toAggregateCriteria(?string $periodFrom = null, ?string $periodTo = null, ?string $contextField = null, ?string $contextId = null, array $buckets = []): AggregateCriteria
    {
        return new AggregateCriteria(
            measures: $this->measures,
            groupBy: $this->groupBy,
            groupGranularity: $this->groupGranularity,
            seriesBy: $this->seriesBy,
            seriesGranularity: $this->seriesGranularity,
            filters: $this->filtersFor($contextField, $contextId),
            periodField: $this->periodField,
            periodFrom: $periodFrom,
            periodTo: $periodTo,
            maxGroups: $this->limit,
            buckets: $buckets,
        );
    }

    /**
     * The report's filters plus, when it is shown inside a record, the one that
     * limits it to what belongs to that record: its context field is the key of the
     * relation that points to the record. The context is a value the server
     * resolved, never something the browser sends as a filter.
     *
     * @return array<string, mixed>
     */
    public function filtersFor(?string $contextField, ?string $contextId): array
    {
        if ($contextField === null || $contextId === null) {
            return $this->filters;
        }

        return [...$this->filters, $contextField => $contextId];
    }

    private static function textOrNull(mixed $value): ?string
    {
        return $value === null || trim((string) $value) === '' ? null : trim((string) $value);
    }
}
