<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\ExecutedSetupPlanGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * PDO directo sobre xplaya_setup_plan_run, mismo criterio que
 * PdoSystemSettingGateway: tabla chica, de forma fija, sin ACL de fila.
 */
final class PdoExecutedSetupPlanGateway implements ExecutedSetupPlanGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function record(?string $moduleName, string $summary, string $planJson): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('setup_plan_run')}
                (id, module_name, summary, plan_json, executed_at, deleted)
             VALUES (:id, :moduleName, :summary, :planJson, NOW(), 0)"
        );
        $stmt->execute([
            'id' => bin2hex(random_bytes(12)),
            'moduleName' => $moduleName,
            'summary' => $summary,
            'planJson' => $planJson,
        ]);
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, module_name, summary, plan_json, executed_at
             FROM {$this->naming->physical('setup_plan_run')}
             WHERE deleted = 0
             ORDER BY executed_at DESC, id DESC"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (string) $row['id'],
                'moduleName' => $row['module_name'] !== null ? (string) $row['module_name'] : null,
                'summary' => (string) $row['summary'],
                'planJson' => (string) $row['plan_json'],
                'executedAt' => (string) $row['executed_at'],
            ];
        }

        return $rows;
    }
}
