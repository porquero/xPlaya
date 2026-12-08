<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Query\AggregateRow;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;

/**
 * Runs a report for an actor and returns plain data a template or a JSON
 * endpoint can use. Everything is read through DataAccess with the actor's own
 * permissions, so two people running the same report see their own numbers.
 */
final class ReportRunner
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
    ) {
    }

    /**
     * @return array<string, mixed> `chart`, `format` and, for a chart, `measures` (aliases),
     *         `groups` (group, series, isOthers, values) and `totals`; for a list, `columns`,
     *         `rows` and `total`. A list ignores the period: the record query has no date range.
     * @param ?string $contextField The key of the relation that points to the record the report is shown in.
     * @param ?string $contextId The id of that record.
     * @param list<string> $path The group chosen at each step of a breakdown, outermost first; empty shows the first level.
     * @throws \Xplaya\Core\Access\Exception\AccessException When the actor may not read what the report uses.
     */
    public function run(Report $report, UserContext $actor, ?string $periodFrom = null, ?string $periodTo = null, ?string $contextField = null, ?string $contextId = null, array $path = []): array
    {
        $definition = $report->definition;

        if ($definition->chart === ChartType::List) {
            return $this->runList($report, $actor, $contextField, $contextId);
        }

        [$level, $buckets] = $definition->atPath($path);
        $result = $this->dataAccess->aggregate($report->entityName, $level->toAggregateCriteria($periodFrom, $periodTo, $contextField, $contextId, $buckets), $actor);

        return [
            'chart' => $definition->chart->value,
            'entity' => $report->entityName,
            'groupField' => $level->groupBy,
            'level' => count($path),
            'levels' => max(1, $definition->depth()),
            'seriesField' => $definition->seriesBy,
            'format' => $definition->format,
            'formats' => array_combine(
                array_map(static fn ($m): string => $m->alias, $definition->measures),
                array_map(static fn ($m): string => $definition->formatOf($m->alias), $definition->measures),
            ),
            'measures' => array_map(static fn ($m): string => $m->alias, $definition->measures),
            'groups' => array_map(static fn (AggregateRow $row): array => [
                'group' => $row->group,
                'series' => $row->series,
                'isOthers' => $row->isOthers,
                'values' => $row->values,
            ], $result->rows),
            'totals' => $result->totals,
        ];
    }

    /** @return array<string, mixed> */
    private function runList(Report $report, UserContext $actor, ?string $contextField, ?string $contextId): array
    {
        $definition = $report->definition;
        $meta = $this->entities->get($report->entityName);
        $result = $this->dataAccess->list($report->entityName, new QueryCriteria(filters: $definition->filtersFor($contextField, $contextId), limit: max(1, $definition->limit)), $actor);

        $columns = [];
        foreach ($meta->layout->listFields as $name) {
            if ($result->rows === [] || array_key_exists($name, $result->rows[0])) {
                $columns[] = $name;
            }
        }

        return [
            'chart' => ChartType::List->value,
            'entity' => $report->entityName,
            'format' => $definition->format,
            'columns' => $columns,
            'rows' => $result->rows,
            'total' => $result->total,
        ];
    }
}
