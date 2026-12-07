<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\ReportPlacementGatewayInterface;
use Xplaya\Core\Access\Dashboard\ReportPlacement;
use Xplaya\Core\Access\Meta\TableNaming;

/** Plain PDO over xplaya_report_placement: a small fixed-shape table with no row ACL. */
final class PdoReportPlacementGateway implements ReportPlacementGatewayInterface
{
    private const COLUMNS = 'id, report_id, destination, entity_name, sort_order';

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function insert(ReportPlacement $placement): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->table()} (id, report_id, destination, entity_name, sort_order, created_at, modified_at, deleted)
             VALUES (:id, :reportId, :destination, :entityName, :sortOrder, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $placement->id,
            'reportId' => $placement->reportId,
            'destination' => $placement->destination,
            'entityName' => $placement->entityName,
            'sortOrder' => $placement->sortOrder,
        ]);
    }

    public function delete(string $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE {$this->table()} SET deleted = 1, modified_at = NOW() WHERE id = :id");
        $stmt->execute(['id' => $id]);
    }

    public function find(string $id): ?ReportPlacement
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findByReport(string $reportId): array
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE report_id = :reportId AND deleted = 0 ORDER BY created_at ASC, id ASC");
        $stmt->execute(['reportId' => $reportId]);

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findFor(string $entityName, string $destination): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE entity_name = :entityName AND destination = :destination AND deleted = 0 ORDER BY sort_order ASC, id ASC"
        );
        $stmt->execute(['entityName' => $entityName, 'destination' => $destination]);

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): ReportPlacement
    {
        return new ReportPlacement(
            (string) $row['id'],
            (string) $row['report_id'],
            (string) $row['destination'],
            (string) $row['entity_name'],
            (int) $row['sort_order'],
        );
    }

    private function table(): string
    {
        return $this->naming->physical('report_placement');
    }
}
