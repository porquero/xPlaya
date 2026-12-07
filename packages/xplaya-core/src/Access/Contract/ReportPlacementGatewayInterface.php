<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Dashboard\ReportPlacement;

/**
 * Storage of where a report is shown outside a dashboard (xplaya_report_placement).
 * Configuration written only through ReportPlacementAdministrator: no row ACL.
 */
interface ReportPlacementGatewayInterface
{
    public function insert(ReportPlacement $placement): void;

    /** Soft delete. */
    public function delete(string $id): void;

    public function find(string $id): ?ReportPlacement;

    /** @return list<ReportPlacement> Of one report, in the order they were made. */
    public function findByReport(string $reportId): array;

    /** @return list<ReportPlacement> Of one destination of one entity, in display order. */
    public function findFor(string $entityName, string $destination): array;
}
