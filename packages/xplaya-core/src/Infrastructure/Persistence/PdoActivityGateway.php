<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\ActivityGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Lectura del historial de actividad, con PDO liso: una sola consulta de
 * forma fija. La escritura no pasa por acá sino por el gateway de DataAccess,
 * para compartir su transacción.
 */
final class PdoActivityGateway implements ActivityGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findForParent(string $parentType, string $parentId, int $limit, int $offset): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, kind, actor_user_id, rule_id, body, changed_fields, created_at
             FROM {$this->naming->physical('record_activity')}
             WHERE parent_type = :parentType AND parent_id = :parentId AND deleted = 0
             ORDER BY created_at DESC, id DESC
             LIMIT :limit OFFSET :offset"
        );
        $stmt->bindValue('parentType', $parentType);
        $stmt->bindValue('parentId', $parentId);
        $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->bindValue('offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => $row['id'],
                'kind' => $row['kind'],
                'actorUserId' => $row['actor_user_id'],
                'ruleId' => $row['rule_id'],
                'body' => $row['body'],
                'changedFields' => $row['changed_fields'],
                'createdAt' => $row['created_at'],
            ];
        }

        return $rows;
    }
}
