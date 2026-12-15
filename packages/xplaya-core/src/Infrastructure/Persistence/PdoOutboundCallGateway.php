<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Connector\OutboundCall;
use Xplaya\Core\Access\Connector\OutboundCallRow;
use Xplaya\Core\Access\Contract\OutboundCallGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over xplaya_outbound_call. It receives the same connection the
 * rest of the engine writes through, so queueing a call inside a save joins
 * that save's transaction.
 */
final class PdoOutboundCallGateway implements OutboundCallGatewayInterface
{
    private const MAX_TEXT = 2000;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function enqueue(OutboundCall $call): bool
    {
        $stmt = $this->pdo->prepare(
            "INSERT IGNORE INTO {$this->table()}
                (id, connector_id, operation_code, rule_id, entity_name, record_id, idempotency_key, request_path, request_body, on_success,
                 status, attempts, next_attempt_at, created_at, deleted)
             VALUES (:id, :connectorId, :operationCode, :ruleId, :entityName, :recordId, :key, :path, :body, :onSuccess,
                 'pending', 0, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $call->id,
            'connectorId' => $call->connectorId,
            'operationCode' => $call->operationCode,
            'ruleId' => $call->ruleId,
            'entityName' => $call->entityName,
            'recordId' => $call->recordId,
            'key' => $call->idempotencyKey,
            'path' => $call->requestPath,
            'body' => $call->requestBody,
            'onSuccess' => $call->onSuccess === [] ? null : json_encode($call->onSuccess, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        return $stmt->rowCount() === 1;
    }

    public function claimDue(int $limit, int $lockSeconds): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM {$this->table()} c
             WHERE c.deleted = 0
               AND ((c.status IN ('pending','failed') AND c.next_attempt_at <= NOW())
                    OR (c.status = 'sending' AND c.locked_until < NOW()))
               AND NOT EXISTS (
                    SELECT 1 FROM {$this->table()} o
                    WHERE o.connector_id = c.connector_id AND o.entity_name = c.entity_name AND o.record_id = c.record_id
                      AND o.seq < c.seq AND o.deleted = 0 AND o.status IN ('pending','failed','sending'))
             ORDER BY c.seq ASC
             LIMIT " . max(1, $limit)
        );
        $stmt->execute();
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $claim = $this->pdo->prepare(
            "UPDATE {$this->table()}
             SET status = 'sending', locked_until = DATE_ADD(NOW(), INTERVAL :lock SECOND), attempts = attempts + 1
             WHERE id = :id AND deleted = 0
               AND ((status IN ('pending','failed') AND next_attempt_at <= NOW())
                    OR (status = 'sending' AND locked_until < NOW()))"
        );

        $won = [];
        foreach ($ids as $id) {
            $claim->execute(['lock' => $lockSeconds, 'id' => $id]);
            if ($claim->rowCount() === 1) {
                $won[] = (string) $id;
            }
        }

        return array_values(array_filter(array_map($this->find(...), $won)));
    }

    public function markDone(string $id, int $httpStatus, string $responseExcerpt): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table()} SET status = 'done', http_status = :http, response_excerpt = :excerpt, error_message = NULL, locked_until = NULL, finished_at = NOW() WHERE id = :id"
        )->execute(['id' => $id, 'http' => $httpStatus, 'excerpt' => mb_substr($responseExcerpt, 0, self::MAX_TEXT)]);
    }

    public function markFailed(string $id, ?int $httpStatus, string $error, int $delaySeconds): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table()} SET status = 'failed', http_status = :http, error_message = :error, locked_until = NULL,
                    next_attempt_at = DATE_ADD(NOW(), INTERVAL :delay SECOND) WHERE id = :id"
        )->execute(['id' => $id, 'http' => $httpStatus, 'error' => mb_substr($error, 0, self::MAX_TEXT), 'delay' => max(0, $delaySeconds)]);
    }

    public function markDead(string $id, ?int $httpStatus, string $error): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table()} SET status = 'dead', http_status = :http, error_message = :error, locked_until = NULL, finished_at = NOW() WHERE id = :id"
        )->execute(['id' => $id, 'http' => $httpStatus, 'error' => mb_substr($error, 0, self::MAX_TEXT)]);
    }

    public function search(?string $status, ?string $connectorId, int $limit, int $offset): array
    {
        $where = ['deleted = 0'];
        $params = [];
        if ($status !== null) {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        if ($connectorId !== null) {
            $where[] = 'connector_id = :connector';
            $params['connector'] = $connectorId;
        }

        $stmt = $this->pdo->prepare(
            "SELECT * FROM {$this->table()} WHERE " . implode(' AND ', $where) . ' ORDER BY seq DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
        $stmt->execute($params);

        return array_map($this->hydrateRow(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findRow(string $id): ?OutboundCallRow
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrateRow($row);
    }

    public function requeue(string $id): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()} SET status = 'pending', attempts = 0, next_attempt_at = NOW(), locked_until = NULL, finished_at = NULL
             WHERE id = :id AND deleted = 0 AND status IN ('failed','dead') AND purged_at IS NULL"
        );
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() === 1;
    }

    public function discard(string $id, string $note): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()} SET status = 'dead', error_message = :note, locked_until = NULL, finished_at = NOW()
             WHERE id = :id AND deleted = 0 AND status IN ('pending','failed')"
        );
        $stmt->execute(['id' => $id, 'note' => mb_substr($note, 0, self::MAX_TEXT)]);

        return $stmt->rowCount() === 1;
    }

    public function purgeContent(int $olderThanDays): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()} SET request_body = NULL, response_excerpt = NULL, purged_at = NOW()
             WHERE deleted = 0 AND purged_at IS NULL AND status IN ('done','dead')
               AND finished_at IS NOT NULL AND finished_at < DATE_SUB(NOW(), INTERVAL :days DAY)"
        );
        $stmt->execute(['days' => max(1, $olderThanDays)]);

        return $stmt->rowCount();
    }

    public function appendNote(string $id, string $note): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table()} SET error_message = LEFT(CONCAT_WS(' ', error_message, :note), " . self::MAX_TEXT . ') WHERE id = :id'
        )->execute(['id' => $id, 'note' => $note]);
    }

    /** @param array<string, mixed> $row */
    private function hydrateRow(array $row): OutboundCallRow
    {
        return new OutboundCallRow(
            (string) $row['id'],
            (string) $row['connector_id'],
            (string) $row['operation_code'],
            (string) $row['entity_name'],
            (string) $row['record_id'],
            (string) $row['status'],
            (int) $row['attempts'],
            (string) $row['next_attempt_at'],
            $row['http_status'] !== null ? (int) $row['http_status'] : null,
            $row['error_message'] !== null ? (string) $row['error_message'] : null,
            $row['response_excerpt'] !== null ? (string) $row['response_excerpt'] : null,
            (string) $row['request_path'],
            $row['request_body'] !== null ? (string) $row['request_body'] : null,
            (string) $row['created_at'],
            $row['finished_at'] !== null ? (string) $row['finished_at'] : null,
            $row['purged_at'] !== null,
        );
    }

    private function find(string $id): ?OutboundCall
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $onSuccess = is_string($row['on_success']) && $row['on_success'] !== '' ? json_decode($row['on_success'], true) : [];

        return new OutboundCall(
            (string) $row['id'],
            (string) $row['connector_id'],
            (string) $row['operation_code'],
            $row['rule_id'] !== null ? (string) $row['rule_id'] : null,
            (string) $row['entity_name'],
            (string) $row['record_id'],
            (string) $row['idempotency_key'],
            (string) $row['request_path'],
            $row['request_body'] !== null ? (string) $row['request_body'] : null,
            is_array($onSuccess) ? array_values($onSuccess) : [],
            (string) $row['status'],
            (int) $row['attempts'],
        );
    }

    private function table(): string
    {
        return $this->naming->physical('outbound_call');
    }
}
