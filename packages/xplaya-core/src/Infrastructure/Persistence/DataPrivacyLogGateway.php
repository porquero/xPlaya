<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\DataPrivacyLogGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Permission\DataPrivacyAction;

/**
 * Plain PDO, like PdoPermissionGateway and ServiceCredentialGateway
 * (docs/05): one small fixed-shape statement, no query builder needed.
 *
 * Deliberately the only gateway in `core/` with no update()/delete(): the
 * table it writes (xplaya_data_privacy_log by default naming) has no
 * `deleted` column, unlike every other table in the schema - an audit
 * trail that can be edited or soft-deleted is not an audit trail
 * (docs/08 §2).
 */
final class DataPrivacyLogGateway implements DataPrivacyLogGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function record(
        string $id,
        string $entityType,
        string $entityId,
        DataPrivacyAction $action,
        array $fields,
        string $userId,
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('data_privacy_log')}
                (id, entity_type, entity_id, action, fields, user_id, created_at)
             VALUES (:id, :entityType, :entityId, :action, :fields, :userId, NOW())"
        );
        $stmt->execute([
            'id' => $id,
            'entityType' => $entityType,
            'entityId' => $entityId,
            'action' => $action->value,
            'fields' => implode(',', $fields),
            'userId' => $userId,
        ]);
    }
}
