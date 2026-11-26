<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * Result of list()/relate(): rows with the field mask already applied
 * (fields the actor cannot read simply do not appear in each row, they are
 * never returned as null) plus the unpaginated total, for
 * list UI.
 *
 * @api
 */
final class ResultCollection
{
    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function __construct(
        public readonly array $rows,
        public readonly int $total,
    ) {
    }
}
