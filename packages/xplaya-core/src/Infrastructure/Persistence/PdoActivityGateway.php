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

    public function search(?string $parentType, ?string $actorUserId, ?string $kind, int $limit, int $offset): array
    {
        $where = ['deleted = 0'];
        $params = [];
        foreach (['parent_type' => $parentType, 'actor_user_id' => $actorUserId, 'kind' => $kind] as $column => $value) {
            if ($value !== null && $value !== '') {
                $where[] = "{$column} = :{$column}";
                $params[$column] = $value;
            }
        }

        $stmt = $this->pdo->prepare(
            "SELECT id, parent_type, parent_id, kind, actor_user_id, rule_id, body, changed_fields, created_at
             FROM {$this->naming->physical('record_activity')}
             WHERE " . implode(' AND ', $where) . '
             ORDER BY created_at DESC, id DESC
             LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->bindValue('offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => $row['id'],
                'parentType' => $row['parent_type'],
                'parentId' => $row['parent_id'],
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

    public function actorIds(): array
    {
        $stmt = $this->pdo->query(
            "SELECT DISTINCT actor_user_id FROM {$this->naming->physical('record_activity')} WHERE deleted = 0"
        );

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function deleteComment(string $commentId, string $parentType, string $parentId, string $actorUserId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('record_activity')}
             SET deleted = 1
             WHERE id = :id AND parent_type = :parentType AND parent_id = :parentId
               AND actor_user_id = :actor AND kind = 'comment' AND deleted = 0"
        );
        $stmt->execute(['id' => $commentId, 'parentType' => $parentType, 'parentId' => $parentId, 'actor' => $actorUserId]);

        return $stmt->rowCount() > 0;
    }

    public function blankComments(string $parentType, string $parentId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('record_activity')}
             SET body = REPEAT('X', CHAR_LENGTH(body))
             WHERE parent_type = :parentType AND parent_id = :parentId
               AND kind IN ('comment', 'automation_comment') AND body IS NOT NULL"
        );
        $stmt->execute(['parentType' => $parentType, 'parentId' => $parentId]);

        return $stmt->rowCount();
    }
}
