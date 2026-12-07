<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Dashboard\Report;

/**
 * Storage of reports (xplaya_report). Configuration read by the dashboards and
 * written only through ReportAdministrator: a small table with no row ACL.
 */
interface ReportGatewayInterface
{
    public function insert(Report $report): void;

    /** The entity of a report never changes: its definition refers to the fields of that entity. */
    public function update(Report $report): void;

    /** Soft delete. */
    public function delete(string $id): void;

    public function find(string $id): ?Report;

    /** @return list<Report> Every report, by entity and then by name. */
    public function findAll(): array;
}
