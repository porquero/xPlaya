<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Channel\Conversation;
use Xplaya\Core\Access\Channel\Reply;
use Xplaya\Core\Access\Contract\ConversationGatewayInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/** Plain PDO over xplaya_channel_conversation and xplaya_channel_message. */
final class PdoConversationGateway implements ConversationGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly IdGeneratorInterface $ids,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function open(string $platform, string $senderId): Conversation
    {
        $person = $platform . ':' . hash('sha256', $senderId);
        $this->pdo->prepare(
            "INSERT IGNORE INTO {$this->table('channel_conversation')} (id, person_key, platform, sender_id)
             VALUES (:id, :person, :platform, :sender)"
        )->execute(['id' => $this->ids->generate(), 'person' => $person, 'platform' => $platform, 'sender' => $senderId]);

        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table('channel_conversation')} WHERE person_key = :person");
        $stmt->execute(['person' => $person]);

        return $this->conversation($stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function addInbound(string $conversationId, string $key, string $text, int $time): void
    {
        $this->insert($conversationId, $key, 'in', $text);
        $this->pdo->prepare(
            "UPDATE {$this->table('channel_conversation')} SET last_inbound_at = GREATEST(last_inbound_at, :time) WHERE id = :id"
        )->execute(['time' => $time, 'id' => $conversationId]);
    }

    public function reply(string $key): ?Reply
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, body, sent_at FROM {$this->table('channel_message')} WHERE external_key = :key AND deleted = 0"
        );
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : new Reply((string) $row['id'], (string) $row['body'], $row['sent_at'] !== null);
    }

    public function addReply(string $conversationId, string $key, string $text): Reply
    {
        $this->insert($conversationId, $key, 'out', $text);

        return $this->reply($key) ?? throw new \LogicException('La respuesta no quedó guardada.');
    }

    public function markSent(Reply $reply, string $conversationId): void
    {
        $this->pdo->prepare("UPDATE {$this->table('channel_message')} SET sent_at = NOW() WHERE id = :id")
            ->execute(['id' => $reply->id]);
        // The notice that an automatic assistant answers went with the first message sent.
        $this->pdo->prepare("UPDATE {$this->table('channel_conversation')} SET disclosed = 1 WHERE id = :id")
            ->execute(['id' => $conversationId]);
    }

    public function history(string $conversationId, string $inboundKey, int $limit): array
    {
        $table = $this->table('channel_message');
        $stmt = $this->pdo->prepare(
            "SELECT direction, body FROM {$table}
             WHERE conversation_id = :conversation AND deleted = 0 AND body IS NOT NULL
               AND (direction = 'in' OR sent_at IS NOT NULL)
               AND seq <= (SELECT seq FROM {$table} m WHERE m.external_key = :key)
             ORDER BY seq DESC LIMIT " . max(1, $limit)
        );
        $stmt->execute(['conversation' => $conversationId, 'key' => $inboundKey]);

        return array_map(static fn (array $row): array => [
            'role' => $row['direction'] === 'in' ? 'user' : 'assistant',
            'content' => (string) $row['body'],
        ], array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function repliesToday(): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->table('channel_message')} WHERE direction = 'out' AND created_at >= CURDATE()"
        );
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    public function setStatus(string $conversationId, string $status): void
    {
        $this->pdo->prepare("UPDATE {$this->table('channel_conversation')} SET status = :status WHERE id = :id AND deleted = 0")
            ->execute(['status' => $status, 'id' => $conversationId]);
    }

    public function setRecord(string $conversationId, string $recordId): void
    {
        $this->pdo->prepare("UPDATE {$this->table('channel_conversation')} SET record_id = :record WHERE id = :id")
            ->execute(['record' => $recordId, 'id' => $conversationId]);
    }

    public function find(string $conversationId): ?Conversation
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table('channel_conversation')} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $conversationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->conversation($row);
    }

    public function erase(string $platform, string $senderId): void
    {
        $stmt = $this->pdo->prepare("SELECT id FROM {$this->table('channel_conversation')} WHERE person_key = :person");
        $stmt->execute(['person' => $platform . ':' . hash('sha256', $senderId)]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            $this->forget((string) $id);
        }
    }

    public function purge(int $olderThanDays): int
    {
        $days = max(1, $olderThanDays);
        $stmt = $this->pdo->prepare(
            "SELECT id FROM {$this->table('channel_conversation')} WHERE deleted = 0 AND last_inbound_at < :limit"
        );
        $stmt->execute(['limit' => time() - $days * 86400]);
        $purged = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->forget((string) $id);
            $purged++;
        }

        // Old messages of conversations that are still going on.
        $messages = $this->pdo->prepare(
            "UPDATE {$this->table('channel_message')} SET body = NULL, deleted = 1
             WHERE deleted = 0 AND created_at < DATE_SUB(NOW(), INTERVAL :days DAY)"
        );
        $messages->execute(['days' => $days]);

        return $purged + $messages->rowCount();
    }

    private function forget(string $conversationId): void
    {
        $this->pdo->prepare("UPDATE {$this->table('channel_message')} SET body = NULL, deleted = 1 WHERE conversation_id = :id")
            ->execute(['id' => $conversationId]);
        $this->pdo->prepare(
            "UPDATE {$this->table('channel_conversation')}
             SET person_key = :key, sender_id = '', record_id = NULL, last_inbound_at = 0, deleted = 1 WHERE id = :id"
        )->execute(['key' => 'erased:' . $conversationId, 'id' => $conversationId]);
    }

    public function recent(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM {$this->table('channel_conversation')} WHERE deleted = 0 ORDER BY last_inbound_at DESC LIMIT " . max(1, $limit)
        );
        $stmt->execute();

        return array_map(fn (array $row): Conversation => $this->conversation($row), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function people(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name FROM {$this->table('user')}
             WHERE user_type = 'regular' AND is_active = 1 AND deleted = 0 ORDER BY name"
        );
        $stmt->execute();

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    private function insert(string $conversationId, string $key, string $direction, string $text): void
    {
        $this->pdo->prepare(
            "INSERT IGNORE INTO {$this->table('channel_message')} (id, conversation_id, external_key, direction, body)
             VALUES (:id, :conversation, :key, :direction, :body)"
        )->execute(['id' => $this->ids->generate(), 'conversation' => $conversationId, 'key' => $key, 'direction' => $direction, 'body' => $text]);
    }

    /** @param array<string, mixed> $row */
    private function conversation(array $row): Conversation
    {
        return new Conversation(
            (string) $row['id'],
            (string) $row['platform'],
            (string) $row['sender_id'],
            (string) $row['status'],
            $row['record_id'] !== null ? (string) $row['record_id'] : null,
            (bool) $row['disclosed'],
            (int) $row['last_inbound_at'],
        );
    }

    private function table(string $name): string
    {
        return $this->naming->physical($name);
    }
}
