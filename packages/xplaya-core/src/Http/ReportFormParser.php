<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Dashboard\ChartType;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Access\Dashboard\Report;
use Xplaya\Core\Access\Dashboard\ReportDefinition;
use Xplaya\Core\Access\Dashboard\ReportLevel;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Query\AggregateMeasure;
use Xplaya\Core\Access\Query\DateGranularity;
use Xplaya\Core\Access\Query\MeasureFunction;

/**
 * Turns what the report form posts into a ReportDefinition, and a saved
 * definition back into what the form shows. The form is guided by the type of
 * chart, so what the chart cannot use is dropped here instead of being
 * rejected: a counter ignores a leftover "group by", a list ignores the
 * measures. Whatever is left is checked by ReportAdministrator.
 *
 * Plain functions of their input; nothing here reads or writes anything.
 */
final class ReportFormParser
{
    /** How many measures, and how many general filters, the form offers. */
    public const MEASURE_SLOTS = 8;

    public const FILTER_SLOTS = 10;

    public const BLANK_MEASURE = ['function' => '', 'field' => '', 'fromField' => '', 'alias' => '', 'format' => 'number', 'filterField' => '', 'filterValue' => '', 'totalField' => '', 'totalValue' => ''];

    /**
     * @param array<string, mixed> $form As posted: name, chart, format, measures[], groupBy, ...
     */
    public static function definitionFrom(array $form, EntityMeta $meta): ReportDefinition
    {
        $chart = ChartType::tryFrom((string) ($form['chart'] ?? '')) ?? ChartType::Bar;

        $measures = [];
        $formats = [];
        if ($chart->isAggregate()) {
            foreach (array_values((array) ($form['measures'] ?? [])) as $position => $slot) {
                $slot = (array) $slot;
                $function = MeasureFunction::tryFrom((string) ($slot['function'] ?? ''));
                if ($function === null) {
                    continue;
                }

                $alias = trim((string) ($slot['alias'] ?? ''));
                $alias = $alias === '' ? 'medida' . ($position + 1) : $alias;
                $formats[$alias] = (string) ($slot['format'] ?? 'number');
                $field = trim((string) ($slot['field'] ?? ''));
                $measures[] = new AggregateMeasure(
                    $alias,
                    $function,
                    $field === '' ? null : $field,
                    self::filtersFrom([[$slot['filterField'] ?? '', $slot['filterValue'] ?? '']]),
                    $function === MeasureFunction::Ratio ? self::filtersFrom([[$slot['totalField'] ?? '', $slot['totalValue'] ?? '']]) : [],
                    $function === MeasureFunction::AvgMinutes && trim((string) ($slot['fromField'] ?? '')) !== '' ? trim((string) $slot['fromField']) : null,
                );
            }
        }

        $grouped = $chart->isAggregate() && $chart !== ChartType::Kpi;
        $groupBy = $grouped ? self::textOrNull($form['groupBy'] ?? null) : null;
        $seriesBy = $grouped && $chart !== ChartType::Pie ? self::textOrNull($form['seriesBy'] ?? null) : null;

        $filters = self::filtersFrom(array_map(
            static fn ($slot): array => [((array) $slot)['field'] ?? '', ((array) $slot)['value'] ?? ''],
            (array) ($form['filters'] ?? []),
        ));

        return new ReportDefinition(
            $chart,
            $measures,
            $groupBy,
            self::granularityFor($meta, $groupBy, $form['groupGranularity'] ?? null),
            $seriesBy,
            self::granularityFor($meta, $seriesBy, $form['seriesGranularity'] ?? null),
            $filters,
            $chart->isAggregate() ? self::textOrNull($form['periodField'] ?? null) : null,
            self::intOr($form['limit'] ?? null, $chart === ChartType::List ? 10 : 12),
            'number',
            $formats,
            $groupBy === null ? [] : self::levelsFrom($meta, (array) ($form['levels'] ?? [])),
            $chart === ChartType::List ? self::columnsFrom((array) ($form['columns'] ?? [])) : [],
        );
    }

    /**
     * @param array<int, mixed> $slots
     * @return list<string>
     */
    private static function columnsFrom(array $slots): array
    {
        $columns = [];
        foreach ($slots as $slot) {
            $field = self::textOrNull($slot);
            if ($field !== null && !in_array($field, $columns, true)) {
                $columns[] = $field;
            }
        }

        return $columns;
    }

    /**
     * @param array<int, mixed> $slots
     * @return list<ReportLevel>
     */
    private static function levelsFrom(EntityMeta $meta, array $slots): array
    {
        $levels = [];
        foreach (array_values($slots) as $slot) {
            $slot = (array) $slot;
            $field = self::textOrNull($slot['field'] ?? null);
            if ($field !== null) {
                $levels[] = new ReportLevel($field, self::granularityFor($meta, $field, $slot['granularity'] ?? null));
            }
        }

        return $levels;
    }

    /**
     * What the form shows for a saved report: always the full number of slots, so
     * the template does not have to know which ones are empty.
     *
     * @return array<string, mixed>
     */
    public static function formFrom(?Report $report): array
    {
        $definition = $report?->definition;

        $measures = [];
        foreach ($definition?->measures ?? [] as $measure) {
            [$filterField, $filterValue] = self::firstFilter($measure->filters);
            [$totalField, $totalValue] = self::firstFilter($measure->denominatorFilters);
            $measures[] = [
                'function' => $measure->function->value,
                'field' => (string) $measure->field,
                'fromField' => (string) $measure->fromField,
                'alias' => $measure->alias,
                'format' => $definition->formatOf($measure->alias),
                'filterField' => $filterField,
                'filterValue' => $filterValue,
                'totalField' => $totalField,
                'totalValue' => $totalValue,
            ];
        }

        $filters = [];
        foreach ($definition?->filters ?? [] as $field => $value) {
            $filters[] = ['field' => (string) $field, 'value' => self::valueText($value)];
        }

        return [
            'name' => $report->name ?? '',
            'chart' => $definition->chart->value ?? ChartType::Bar->value,
            'measures' => self::atLeastOne($measures, self::BLANK_MEASURE, self::MEASURE_SLOTS),
            'groupBy' => (string) ($definition->groupBy ?? ''),
            'groupGranularity' => $definition?->groupGranularity?->value ?? '',
            'seriesBy' => (string) ($definition->seriesBy ?? ''),
            'seriesGranularity' => $definition?->seriesGranularity?->value ?? '',
            'levels' => self::levelSlots(array_map(static fn (ReportLevel $l): array => ['field' => $l->field, 'granularity' => $l->granularity?->value ?? ''], $definition->levels ?? [])),
            'columns' => self::columnSlots($definition->columns ?? []),
            'filters' => self::atLeastOne($filters, ['field' => '', 'value' => ''], self::FILTER_SLOTS),
            'periodField' => (string) ($definition->periodField ?? ''),
            'limit' => (string) ($definition->limit ?? 12),
        ];
    }

    /**
     * The same shape as formFrom(), from what was posted, so a refused form is
     * shown again exactly as it was typed.
     *
     * @param array<string, mixed> $posted
     * @return array<string, mixed>
     */
    public static function formFromPost(array $posted): array
    {
        $blankMeasure = self::BLANK_MEASURE;
        $measures = array_map(static fn ($slot): array => [...$blankMeasure, ...array_map('strval', array_filter((array) $slot, 'is_scalar'))], array_values((array) ($posted['measures'] ?? [])));
        $filters = array_map(static fn ($slot): array => ['field' => (string) (((array) $slot)['field'] ?? ''), 'value' => (string) (((array) $slot)['value'] ?? '')], array_values((array) ($posted['filters'] ?? [])));

        return [
            'name' => (string) ($posted['name'] ?? ''),
            'chart' => (string) ($posted['chart'] ?? ChartType::Bar->value),
            'measures' => self::atLeastOne($measures, $blankMeasure, self::MEASURE_SLOTS),
            'groupBy' => (string) ($posted['groupBy'] ?? ''),
            'groupGranularity' => (string) ($posted['groupGranularity'] ?? ''),
            'seriesBy' => (string) ($posted['seriesBy'] ?? ''),
            'seriesGranularity' => (string) ($posted['seriesGranularity'] ?? ''),
            'levels' => self::levelSlots(array_map(static fn ($slot): array => ['field' => (string) (((array) $slot)['field'] ?? ''), 'granularity' => (string) (((array) $slot)['granularity'] ?? '')], array_values((array) ($posted['levels'] ?? [])))),
            'columns' => self::columnSlots(array_map('strval', array_filter(array_values((array) ($posted['columns'] ?? [])), 'is_scalar'))),
            'filters' => self::atLeastOne($filters, ['field' => '', 'value' => ''], self::FILTER_SLOTS),
            'periodField' => (string) ($posted['periodField'] ?? ''),
            'limit' => (string) ($posted['limit'] ?? ''),
        ];
    }

    /**
     * Always the full number of column slots, so the template does not have to know which are empty.
     *
     * @param array<int, string> $columns
     * @return list<string>
     */
    private static function columnSlots(array $columns): array
    {
        $columns = array_slice(array_values($columns), 0, ReportAdministrator::MAX_LIST_COLUMNS);

        return [...$columns, ...array_fill(0, ReportAdministrator::MAX_LIST_COLUMNS - count($columns), '')];
    }

    /**
     * Always the full number of level slots, so the template does not have to know which are empty.
     *
     * @param list<array{field: string, granularity: string}> $levels
     * @return list<array{field: string, granularity: string}>
     */
    private static function levelSlots(array $levels): array
    {
        $levels = array_slice($levels, 0, ReportDefinition::MAX_LEVELS);

        return [...$levels, ...array_fill(0, ReportDefinition::MAX_LEVELS - count($levels), ['field' => '', 'granularity' => ''])];
    }

    /**
     * "Retail" is one value; "Retail, Banca" is any of them. Returns the scalar
     * or the list a filter takes, null when there is nothing to filter by.
     */
    public static function valuesFrom(string $text): string|array|null
    {
        $values = array_values(array_filter(array_map('trim', explode(',', $text)), static fn (string $v): bool => $v !== ''));

        return match (count($values)) {
            0 => null,
            1 => $values[0],
            default => $values,
        };
    }

    /**
     * @param list<array{0: mixed, 1: mixed}> $pairs Field and typed values.
     * @return array<string, mixed>
     */
    private static function filtersFrom(array $pairs): array
    {
        $filters = [];
        foreach ($pairs as [$field, $text]) {
            $field = trim((string) $field);
            $values = self::valuesFrom((string) $text);
            if ($field !== '' && $values !== null) {
                $filters[$field] = $values;
            }
        }

        return $filters;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: string}
     */
    private static function firstFilter(array $filters): array
    {
        foreach ($filters as $field => $value) {
            return [(string) $field, self::valueText($value)];
        }

        return ['', ''];
    }

    private static function valueText(mixed $value): string
    {
        return is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
    }

    /** A granularity only means something on a date field; elsewhere it is dropped. */
    private static function granularityFor(EntityMeta $meta, ?string $field, mixed $posted): ?DateGranularity
    {
        $type = $field === null ? null : $meta->fieldByLogicalName($field)?->type;
        if ($type !== FieldType::Date && $type !== FieldType::DateTime) {
            return null;
        }

        return DateGranularity::tryFrom((string) $posted);
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, string> $blank
     * @return list<array<string, string>>
     */
    /**
     * The rows the form shows: the ones there are, never fewer than one and never
     * more than the form allows; the administrator adds the rest.
     *
     * @param list<array<string, string>> $rows
     * @param array<string, string> $blank
     * @return list<array<string, string>>
     */
    private static function atLeastOne(array $rows, array $blank, int $max): array
    {
        $rows = array_slice($rows, 0, $max);

        return $rows === [] ? [$blank] : $rows;
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, string> $blank
     * @return list<array<string, string>>
     */
    private static function padded(array $rows, int $slots, array $blank): array
    {
        $rows = array_slice($rows, 0, $slots);
        while (count($rows) < $slots) {
            $rows[] = $blank;
        }

        return $rows;
    }

    private static function textOrNull(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private static function intOr(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }
}
