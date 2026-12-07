<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\ReportGatewayInterface;
use Xplaya\Core\Access\Dashboard\Report;
use Xplaya\Core\Access\Dashboard\ReportDefinition;
use Xplaya\Core\Access\Meta\TableNaming;

/** Plain PDO over xplaya_report: a small fixed-shape table with no row ACL, written only through ReportAdministrator. */
final class PdoReportGateway implements ReportGatewayInterface
{
    private const COLUMNS = 'id, name, entity_name, definition';

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function insert(Report $report): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->table()} (id, name, entity_name, definition, created_at, modified_at, deleted)
             VALUES (:id, :name, :entityName, :definition, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $report->id,
            'name' => $report->name,
            'entityName' => $report->entityName,
            'definition' => $this->encode($report),
        ]);
    }

    public function update(Report $report): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()} SET name = :name, definition = :definition, modified_at = NOW() WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $report->id, 'name' => $report->name, 'definition' => $this->encode($report)]);
    }

    public function delete(string $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE {$this->table()} SET deleted = 1, modified_at = NOW() WHERE id = :id");
        $stmt->execute(['id' => $id]);
    }

    public function find(string $id): ?Report
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE deleted = 0 ORDER BY entity_name ASC, name ASC, id ASC");

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function encode(Report $report): string
    {
        return json_encode($report->definition->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Report
    {
        return new Report(
            (string) $row['id'],
            (string) $row['name'],
            (string) $row['entity_name'],
            ReportDefinition::fromArray((array) json_decode((string) $row['definition'], true, 512, JSON_THROW_ON_ERROR)),
        );
    }

    private function table(): string
    {
        return $this->naming->physical('report');
    }
}
