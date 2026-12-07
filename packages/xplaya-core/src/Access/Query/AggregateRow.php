<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * @api
 */
final class AggregateRow
{
    /**
     * @param ?string $group Bucket key; '' when the record has no value; null when the aggregate has no grouping.
     * @param ?string $series Series key, same conventions.
     * @param array<string, float|null> $values Measure alias => value (null when undefined, e.g. an average over nothing).
     * @param bool $isOthers True for the row that gathers the groups beyond the cap.
     */
    public function __construct(
        public readonly ?string $group,
        public readonly ?string $series,
        public readonly array $values,
        public readonly bool $isOthers = false,
    ) {
    }
}
