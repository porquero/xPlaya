<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Channel\ChannelEvent;
use Xplaya\Core\Access\Channel\ChannelEventRow;
use Xplaya\Core\Access\Channel\ChannelSettings;
use Xplaya\Core\Access\Channel\IncomingEvent;
use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/** Plain PDO over xplaya_channel_setting (one row) and xplaya_channel_event (the queue). */
final class PdoChannelGateway implements ChannelGatewayInterface
{
    private const MAX_ERROR = 500;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function settings(): ChannelSettings
    {
        $row = $this->settingsRow();
        if ($row === null) {
            return new ChannelSettings();
        }

        return new ChannelSettings(
            (bool) $row['enabled'],
            (string) $row['verify_token'],
            $row['app_secret'] !== null,
            $row['page_token'] !== null,
            (string) $row['graph_version'],
        );
    }

    public function saveSettings(bool $enabled, string $graphVersion, ?string $encryptedAppSecret, ?string $encryptedPageToken): void
    {
        $this->ensureSettingsRow();
        $this->pdo->prepare(
            "UPDATE {$this->table('channel_setting')}
             SET enabled = :enabled, graph_version = :version,
                 app_secret = COALESCE(:appSecret, app_secret), page_token = COALESCE(:pageToken, page_token)
             WHERE id = 1"
        )->execute([
            'enabled' => (int) $enabled,
            'version' => $graphVersion,
            'appSecret' => $encryptedAppSecret,
            'pageToken' => $encryptedPageToken,
        ]);
    }

    public function saveVerifyToken(string $token): void
    {
        $this->ensureSettingsRow();
        $this->pdo->prepare("UPDATE {$this->table('channel_setting')} SET verify_token = :token WHERE id = 1")
            ->execute(['token' => $token]);
    }

    public function encryptedAppSecret(): ?string
    {
        $value = $this->settingsRow()['app_secret'] ?? null;

        return $value === null ? null : (string) $value;
    }

    public function encryptedPageToken(): ?string
    {
        $value = $this->settingsRow()['page_token'] ?? null;

        return $value === null ? null : (string) $value;
    }

    public function leadConfig(): array
    {
        $config = json_decode((string) ($this->settingsRow()['lead_config'] ?? ''), true);

        return is_array($config) ? $config : [];
    }

    public function saveLeadConfig(array $config): void
    {
        $this->ensureSettingsRow();
        $this->pdo->prepare("UPDATE {$this->table('channel_setting')} SET lead_config = :config WHERE id = 1")
            ->execute(['config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    public function eraseEvents(string $personKey): void
    {
        // The external key stays, so an event Meta sends again is still ignored.
        $this->pdo->prepare(
            "UPDATE {$this->table('channel_event')}
             SET payload = NULL, person_key = '', deleted = 1,
                 status = CASE WHEN status = 'done' THEN 'done' ELSE 'dead' END
             WHERE person_key = :person"
        )->execute(['person' => $personKey]);
    }

    public function purgeEvents(int $olderThanDays): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table('channel_event')}
             SET payload = NULL, person_key = '', deleted = 1
             WHERE deleted = 0 AND status IN ('done','dead') AND created_at < DATE_SUB(NOW(), INTERVAL :days DAY)"
        );
        $stmt->execute(['days' => max(1, $olderThanDays)]);

        return $stmt->rowCount();
    }

    public function agentConfig(): array
    {
        $config = json_decode((string) ($this->settingsRow()['agent_config'] ?? ''), true);

        return is_array($config) ? $config : [];
    }

    public function saveAgentConfig(array $config): void
    {
        $this->ensureSettingsRow();
        $this->pdo->prepare("UPDATE {$this->table('channel_setting')} SET agent_config = :config WHERE id = 1")
            ->execute(['config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    public function serviceUsers(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name FROM {$this->table('user')}
             WHERE user_type = 'service' AND is_active = 1 AND deleted = 0 AND id <> 'user-system' ORDER BY name"
        );
        $stmt->execute();

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    public function enqueue(string $id, IncomingEvent $event): bool
    {
        $stmt = $this->pdo->prepare(
            "INSERT IGNORE INTO {$this->table('channel_event')}
                (id, kind, platform, external_key, person_key, event_time, payload, status, attempts, next_attempt_at, created_at, deleted)
             VALUES (:id, :kind, :platform, :externalKey, :personKey, :eventTime, :payload, 'pending', 0, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $id,
            'kind' => $event->kind,
            'platform' => $event->platform,
            'externalKey' => $event->externalKey,
            'personKey' => $event->personKey,
            'eventTime' => $event->eventTime,
            'payload' => json_encode($event->payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        return $stmt->rowCount() === 1;
    }

    public function claimDue(array $kinds, int $limit, int $lockSeconds): array
    {
        if ($kinds === []) {
            return [];
        }
        $table = $this->table('channel_event');
        $due = "((c.status IN ('pending','failed') AND c.next_attempt_at <= NOW()) OR (c.status = 'processing' AND c.locked_until < NOW()))";

        // A person's event waits while an earlier one is unfinished or any one of theirs is being processed.
        $stmt = $this->pdo->prepare(
            "SELECT c.id FROM {$table} c
             WHERE c.deleted = 0 AND c.kind IN (" . implode(',', array_fill(0, count($kinds), '?')) . ") AND {$due}
               AND NOT EXISTS (
                    SELECT 1 FROM {$table} o
                    WHERE o.person_key = c.person_key AND o.id <> c.id AND o.deleted = 0
                      AND ((o.status = 'processing' AND o.locked_until >= NOW())
                           OR (o.status IN ('pending','failed','processing')
                               AND (o.event_time < c.event_time OR (o.event_time = c.event_time AND o.seq < c.seq)))))
             ORDER BY c.event_time ASC, c.seq ASC
             LIMIT " . max(1, $limit)
        );
        $stmt->execute(array_values($kinds));
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $claim = $this->pdo->prepare(
            "UPDATE {$table} c
             SET c.status = 'processing', c.locked_until = DATE_ADD(NOW(), INTERVAL :lock SECOND), c.attempts = c.attempts + 1
             WHERE c.id = :id AND c.deleted = 0 AND {$due}"
        );
        $read = $this->pdo->prepare("SELECT * FROM {$table} WHERE id = :id");

        $events = [];
        foreach ($ids as $id) {
            $claim->execute(['lock' => $lockSeconds, 'id' => $id]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $read->execute(['id' => $id]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            $payload = is_string($row['payload']) ? json_decode($row['payload'], true) : null;
            $events[] = new ChannelEvent(
                (string) $row['id'],
                (string) $row['kind'],
                (string) $row['platform'],
                (string) $row['person_key'],
                is_array($payload) ? $payload : [],
                (int) $row['attempts'],
            );
        }

        return $events;
    }

    public function markDone(string $id): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table('channel_event')} SET status = 'done', error_message = NULL, locked_until = NULL, finished_at = NOW() WHERE id = :id"
        )->execute(['id' => $id]);
    }

    public function markFailed(string $id, string $error, int $delaySeconds): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table('channel_event')} SET status = 'failed', error_message = :error, locked_until = NULL,
                    next_attempt_at = DATE_ADD(NOW(), INTERVAL :delay SECOND) WHERE id = :id"
        )->execute(['id' => $id, 'error' => mb_substr($error, 0, self::MAX_ERROR), 'delay' => max(0, $delaySeconds)]);
    }

    public function markDead(string $id, string $error): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table('channel_event')} SET status = 'dead', error_message = :error, locked_until = NULL, finished_at = NOW() WHERE id = :id"
        )->execute(['id' => $id, 'error' => mb_substr($error, 0, self::MAX_ERROR)]);
    }

    public function release(string $id): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table('channel_event')} SET status = 'pending', attempts = attempts - 1, locked_until = NULL
             WHERE id = :id AND status = 'processing'"
        )->execute(['id' => $id]);
    }

    public function recentEvents(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, kind, platform, status, attempts, error_message, created_at, finished_at
             FROM {$this->table('channel_event')} WHERE deleted = 0 ORDER BY seq DESC LIMIT " . max(1, $limit)
        );
        $stmt->execute();

        return array_map(static fn (array $row): ChannelEventRow => new ChannelEventRow(
            (string) $row['id'],
            (string) $row['kind'],
            (string) $row['platform'],
            (string) $row['status'],
            (int) $row['attempts'],
            $row['error_message'] !== null ? (string) $row['error_message'] : null,
            (string) $row['created_at'],
            $row['finished_at'] !== null ? (string) $row['finished_at'] : null,
        ), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function requeue(string $id): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table('channel_event')}
             SET status = 'pending', attempts = 0, next_attempt_at = NOW(), locked_until = NULL, finished_at = NULL
             WHERE id = :id AND deleted = 0 AND status IN ('failed','dead') AND payload IS NOT NULL"
        );
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() === 1;
    }

    /** @return array<string, mixed>|null */
    private function settingsRow(): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table('channel_setting')} WHERE id = 1");
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    private function ensureSettingsRow(): void
    {
        $this->pdo->prepare("INSERT IGNORE INTO {$this->table('channel_setting')} (id) VALUES (1)")->execute();
    }

    private function table(string $name): string
    {
        return $this->naming->physical($name);
    }
}
