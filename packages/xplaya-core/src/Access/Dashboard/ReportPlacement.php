<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * Where a report is shown outside a dashboard: in a strip above the detail of
 * the records of an entity, or above the list of that entity.
 *
 * @api
 */
final class ReportPlacement
{
    public const ABOVE_DETAIL = 'aboveDetail';

    public const ABOVE_LIST = 'aboveList';

    public const DESTINATIONS = [self::ABOVE_DETAIL, self::ABOVE_LIST];

    public function __construct(
        public readonly string $id,
        public readonly string $reportId,
        public readonly string $destination,
        public readonly string $entityName,
        public readonly int $sortOrder = 0,
    ) {
    }
}
