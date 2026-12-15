<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\NotificationGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Notification\NotificationRow;
use Xplaya\Core\Access\Notification\PendingEmail;

/**
 * Plain PDO over the notice table. It receives the same connection the rest of
 * the engine writes through, so a notice queued by a rule joins that save's
 * transaction. The person and membership tables are only read, to find who a
 * notice reaches.
 */
final class PdoNotificationGateway implements NotificationGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function insert(string $id, string $userId, string $title, ?string $body, ?string $entityName, ?string $recordId, ?string $ruleId, string $idempotencyKey, bool $sendEmail): bool
    {
        $stmt = $this->pdo->prepare(
            "INSERT IGNORE INTO {$this->table()}
                (id, user_id, title, body, entity_name, record_id, rule_id, idempotency_key, email_status, email_attempts, email_next_at, created_at, deleted)
             VALUES (:id, :user, :title, :body, :entity, :record, :rule, :key, :status, 0, " . ($sendEmail ? 'NOW()' : 'NULL') . ', NOW(), 0)'
        );
        $stmt->execute([
            'id' => $id,
            'user' => $userId,
            'title' => $title,
            'body' => $body,
            'entity' => $entityName,
            'record' => $recordId,
            'rule' => $ruleId,
            'key' => $idempotencyKey,
            'status' => $sendEmail ? 'pending' : 'none',
        ]);

        return $stmt->rowCount() === 1;
    }

    public function receivingUserIds(array $userIds): array
    {
        return $this->column(
            "SELECT id FROM {$this->userTable()} WHERE deleted = 0 AND is_active = 1 AND user_type = 'regular'",
            'id',
            $userIds,
        );
    }

    public function userIdsInTeams(array $teamIds): array
    {
        return $this->column("SELECT DISTINCT user_id FROM {$this->naming->physical('user_team')} WHERE deleted = 0", 'team_id', $teamIds);
    }

    public function userIdsInRoles(array $roleIds): array
    {
        return $this->column("SELECT DISTINCT user_id FROM {$this->naming->physical('user_role')} WHERE deleted = 0", 'role_id', $roleIds);
    }

    public function forUser(string $userId, bool $onlyUnread, int $limit, int $offset): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, title, body, entity_name, record_id, read_at, created_at FROM {$this->table()}
             WHERE user_id = :user AND deleted = 0" . ($onlyUnread ? ' AND read_at IS NULL' : '') . '
             ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
        $stmt->execute(['user' => $userId]);

        return array_map(static fn (array $r): NotificationRow => new NotificationRow(
            (string) $r['id'],
            (string) $r['title'],
            $r['body'] === null ? null : (string) $r['body'],
            $r['entity_name'] === null ? null : (string) $r['entity_name'],
            $r['record_id'] === null ? null : (string) $r['record_id'],
            $r['read_at'] !== null,
            (string) $r['created_at'],
        ), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function countForUser(string $userId, bool $onlyUnread): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->table()} WHERE user_id = :user AND deleted = 0" . ($onlyUnread ? ' AND read_at IS NULL' : '')
        );
        $stmt->execute(['user' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    public function markRead(string $userId, ?array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $sql = "UPDATE {$this->table()} SET read_at = NOW() WHERE user_id = ? AND deleted = 0 AND read_at IS NULL";
        $params = [$userId];
        if ($ids !== null) {
            $sql .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...array_map('strval', $ids));
        }
        $this->pdo->prepare($sql)->execute($params);
    }

    public function claimEmailsDue(int $limit, int $lockSeconds): array
    {
        $select = $this->pdo->prepare(
            "SELECT id FROM {$this->table()}
             WHERE deleted = 0
               AND ((email_status IN ('pending','failed') AND email_next_at <= NOW())
                    OR (email_status = 'sending' AND email_locked_until < NOW()))
             ORDER BY created_at ASC LIMIT " . max(1, $limit)
        );
        $select->execute();

        $claim = $this->pdo->prepare(
            "UPDATE {$this->table()}
             SET email_status = 'sending', email_locked_until = DATE_ADD(NOW(), INTERVAL :lock SECOND), email_attempts = email_attempts + 1
             WHERE id = :id AND deleted = 0
               AND ((email_status IN ('pending','failed') AND email_next_at <= NOW())
                    OR (email_status = 'sending' AND email_locked_until < NOW()))"
        );

        $won = [];
        foreach ($select->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $claim->execute(['lock' => $lockSeconds, 'id' => $id]);
            if ($claim->rowCount() === 1) {
                $won[] = (string) $id;
            }
        }
        if ($won === []) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            "SELECT n.id, n.title, n.body, n.entity_name, n.record_id, n.email_attempts, u.email, u.name
             FROM {$this->table()} n JOIN {$this->userTable()} u ON u.id = n.user_id
             WHERE n.id IN (" . implode(',', array_fill(0, count($won), '?')) . ')'
        );
        $stmt->execute($won);

        $found = [];
        $emails = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $found[(string) $r['id']] = true;
            $emails[] = new PendingEmail(
                (string) $r['id'],
                (string) $r['email'],
                (string) $r['name'],
                (string) $r['title'],
                $r['body'] === null ? null : (string) $r['body'],
                $r['entity_name'] === null ? null : (string) $r['entity_name'],
                $r['record_id'] === null ? null : (string) $r['record_id'],
                (int) $r['email_attempts'],
            );
        }
        foreach ($won as $id) {
            if (!isset($found[$id])) {
                $this->markEmailDead($id, 'La persona ya no existe.');
            }
        }

        return $emails;
    }

    public function markEmailSent(string $id): void
    {
        $this->pdo->prepare("UPDATE {$this->table()} SET email_status = 'sent', email_error = NULL, email_locked_until = NULL WHERE id = :id")->execute(['id' => $id]);
    }

    public function markEmailFailed(string $id, string $error, int $delaySeconds): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table()} SET email_status = 'failed', email_error = :error, email_locked_until = NULL,
                    email_next_at = DATE_ADD(NOW(), INTERVAL :delay SECOND) WHERE id = :id"
        )->execute(['id' => $id, 'error' => mb_substr($error, 0, 500), 'delay' => max(0, $delaySeconds)]);
    }

    public function markEmailDead(string $id, string $error): void
    {
        $this->pdo->prepare("UPDATE {$this->table()} SET email_status = 'dead', email_error = :error, email_locked_until = NULL WHERE id = :id")
            ->execute(['id' => $id, 'error' => mb_substr($error, 0, 500)]);
    }

    public function purgeRead(int $days): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()} SET deleted = 1
             WHERE deleted = 0 AND read_at IS NOT NULL AND read_at < DATE_SUB(NOW(), INTERVAL :days DAY)
               AND email_status IN ('none','sent','dead')"
        );
        $stmt->execute(['days' => max(1, $days)]);

        return $stmt->rowCount();
    }

    /**
     * Runs "$base AND $column IN (...)" with the given values (in chunks) and
     * returns the first column of every row, without repeats.
     *
     * @param array<int, string> $values
     * @return array<int, string>
     */
    private function column(string $base, string $column, array $values): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $values))), 200) as $chunk) {
            $stmt = $this->pdo->prepare($base . " AND {$column} IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
                $found[(string) $value] = true;
            }
        }

        return array_keys($found);
    }

    private function table(): string
    {
        return $this->naming->physical('notification');
    }

    private function userTable(): string
    {
        return $this->naming->physical('user');
    }
}
