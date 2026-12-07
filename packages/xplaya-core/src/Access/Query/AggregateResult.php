<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * @api
 */
final class AggregateResult
{
    /**
     * @param list<AggregateRow> $rows
     * @param array<string, float|null> $totals Measure alias => value over every record the actor can see, ignoring the cap.
     */
    public function __construct(
        public readonly array $rows,
        public readonly array $totals,
    ) {
    }
}
