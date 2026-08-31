<?php

declare(strict_types=1);

namespace Xplaya\Core\Security;

/**
 * What you hand to isGranted()/denyAccessUnlessGranted() when asking about
 * one specific record: its entity type plus the raw row already fetched.
 *
 * It carries the row rather than just an id on purpose - the voter must not
 * issue its own query to answer, or a list view would turn into N+1
 * permission checks. DataAccess has the row in hand already.
 */
final class RecordReference
{
    /** @param array<string, mixed> $row Raw database row, keyed by physical column name. */
    public function __construct(
        public readonly string $entityType,
        public readonly array $row,
    ) {
    }
}
