<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * Where a report is shown outside a dashboard: in a strip above the detail of
 * the records of an entity, in a column to the right of that detail, or above
 * the list of that entity.
 *
 * @api
 */
final class ReportPlacement
{
    public const ABOVE_DETAIL = 'aboveDetail';

    public const RIGHT_OF_DETAIL = 'rightOfDetail';

    public const ABOVE_LIST = 'aboveList';

    public const DESTINATIONS = [self::ABOVE_DETAIL, self::RIGHT_OF_DETAIL, self::ABOVE_LIST];

    /** The places inside a record: they show what belongs to that record. */
    public const DETAIL_DESTINATIONS = [self::ABOVE_DETAIL, self::RIGHT_OF_DETAIL];

    public function __construct(
        public readonly string $id,
        public readonly string $reportId,
        public readonly string $destination,
        public readonly string $entityName,
        public readonly int $sortOrder = 0,
    ) {
    }
}
