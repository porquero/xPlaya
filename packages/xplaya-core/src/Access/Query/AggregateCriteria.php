<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * What DataAccess::aggregate() should compute. Like QueryCriteria it is
 * always combined with AND alongside the ACL predicate, and every field it
 * names must be readable by the actor.
 *
 * @api
 */
final class AggregateCriteria
{
    /**
     * @param list<AggregateMeasure> $measures At least one.
     * @param ?string $groupBy Logical field to group by.
     * @param ?DateGranularity $groupGranularity Required when $groupBy is a date field, rejected otherwise.
     * @param ?string $seriesBy Optional second dimension.
     * @param array<string, mixed> $filters Applied to every measure.
     * @param ?string $periodField Logical date field the period acts on.
     * @param ?string $periodFrom First day included, 'Y-m-d'.
     * @param ?string $periodTo Last day included, 'Y-m-d'.
     * @param int $maxGroups Groups kept before the rest collapse into one "others" row.
     * @param list<AggregateBucket> $buckets Groups already chosen: only the records inside all of them count.
     * @param ?string $excludeId Id of one record that does not count: the one being deleted, still present while its rules run.
     */
    public function __construct(
        public readonly array $measures,
        public readonly ?string $groupBy = null,
        public readonly ?DateGranularity $groupGranularity = null,
        public readonly ?string $seriesBy = null,
        public readonly ?DateGranularity $seriesGranularity = null,
        public readonly array $filters = [],
        public readonly ?string $periodField = null,
        public readonly ?string $periodFrom = null,
        public readonly ?string $periodTo = null,
        public readonly int $maxGroups = 12,
        public readonly array $buckets = [],
        public readonly ?string $excludeId = null,
    ) {
    }
}
