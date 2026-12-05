<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\HelpGatewayInterface;
use Xplaya\Core\Access\Help\HelpEntry;
use Xplaya\Core\Access\Help\HelpStep;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over xplaya_help and xplaya_help_context: small fixed-shape
 * tables with no row ACL, written only through HelpAdministrator and the
 * seed importer. It shares the DBAL connection's PDO, so what it writes joins
 * the transaction of the import that is running.
 */
final class PdoHelpGateway implements HelpGatewayInterface
{
    private const COLUMNS = 'id, help_key, title, summary, roles, entry_contexts, steps, sort_order, next_key, origin, seed_version, local_version, is_active';

    private const ORDER = 'sort_order ASC, help_key ASC';

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function save(HelpEntry $entry): string
    {
        $stmt = $this->pdo->prepare("SELECT id FROM {$this->table()} WHERE help_key = :key");
        $stmt->execute(['key' => $entry->key]);
        $existingId = $stmt->fetchColumn();
        $id = $existingId === false ? $entry->id : (string) $existingId;

        $values = [
            'title' => $entry->title,
            'summary' => $entry->summary,
            'roles' => json_encode($entry->roles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'entryContexts' => json_encode($entry->entryContexts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'steps' => json_encode(array_map(static fn (HelpStep $s): array => $s->toArray(), $entry->steps), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'sortOrder' => $entry->sortOrder,
            'nextKey' => $entry->nextKey,
            'origin' => $entry->origin,
            'seedVersion' => $entry->seedVersion,
            'localVersion' => $entry->localVersion,
            'isActive' => (int) $entry->isActive,
        ];

        if ($existingId === false) {
            $this->pdo->prepare(
                "INSERT INTO {$this->table()}
                    (id, help_key, title, summary, roles, entry_contexts, steps, sort_order, next_key, origin, seed_version, local_version, is_active, created_at, modified_at, deleted)
                 VALUES (:id, :key, :title, :summary, :roles, :entryContexts, :steps, :sortOrder, :nextKey, :origin, :seedVersion, :localVersion, :isActive, NOW(), NOW(), 0)"
            )->execute(['id' => $id, 'key' => $entry->key, ...$values]);
        } else {
            $this->pdo->prepare(
                "UPDATE {$this->table()}
                 SET title = :title, summary = :summary, roles = :roles, entry_contexts = :entryContexts, steps = :steps,
                     sort_order = :sortOrder, next_key = :nextKey, origin = :origin, seed_version = :seedVersion,
                     local_version = :localVersion, is_active = :isActive, deleted = 0, modified_at = NOW()
                 WHERE id = :id"
            )->execute(['id' => $id, ...$values]);
        }

        $this->pdo->prepare("DELETE FROM {$this->contextTable()} WHERE help_id = :id")->execute(['id' => $id]);
        $insert = $this->pdo->prepare("INSERT INTO {$this->contextTable()} (help_id, context) VALUES (:id, :context)");
        foreach ($entry->contexts() as $context) {
            $insert->execute(['id' => $id, 'context' => $context]);
        }

        return $id;
    }

    public function delete(string $id): void
    {
        $this->pdo->prepare("UPDATE {$this->table()} SET deleted = 1, modified_at = NOW() WHERE id = :id")->execute(['id' => $id]);
        $this->pdo->prepare("DELETE FROM {$this->contextTable()} WHERE help_id = :id")->execute(['id' => $id]);
    }

    public function find(string $id): ?HelpEntry
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findByKey(string $key): ?HelpEntry
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE help_key = :key AND deleted = 0");
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE deleted = 0 ORDER BY " . self::ORDER);

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findActiveByContexts(array $contexts): array
    {
        if ($contexts === []) {
            return [];
        }

        $marks = implode(', ', array_fill(0, count($contexts), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT ' . $this->qualified() . " FROM {$this->table()} h
             WHERE h.deleted = 0 AND h.is_active = 1
               AND h.id IN (SELECT help_id FROM {$this->contextTable()} WHERE context IN ($marks))
             ORDER BY h.sort_order ASC, h.help_key ASC"
        );
        $stmt->execute(array_values($contexts));

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function existingRoleIds(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        $marks = implode(', ', array_fill(0, count($roleIds), '?'));
        $stmt = $this->pdo->prepare("SELECT id FROM {$this->naming->physical('role')} WHERE deleted = 0 AND id IN ($marks)");
        $stmt->execute(array_values($roleIds));

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function qualified(): string
    {
        return implode(', ', array_map(static fn (string $c): string => 'h.' . trim($c), explode(',', self::COLUMNS)));
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): HelpEntry
    {
        /** @var list<string> $roles */
        $roles = json_decode((string) $row['roles'], true, 512, JSON_THROW_ON_ERROR);
        /** @var list<string> $entryContexts */
        $entryContexts = json_decode((string) $row['entry_contexts'], true, 512, JSON_THROW_ON_ERROR);
        /** @var list<array{text: string, context?: string}> $steps */
        $steps = json_decode((string) $row['steps'], true, 512, JSON_THROW_ON_ERROR);

        return new HelpEntry(
            (string) $row['id'],
            (string) $row['help_key'],
            (string) $row['title'],
            (string) $row['summary'],
            $roles,
            $entryContexts,
            array_map(static fn (array $s): HelpStep => new HelpStep((string) $s['text'], isset($s['context']) ? (string) $s['context'] : null), $steps),
            (int) $row['sort_order'],
            $row['next_key'] === null ? null : (string) $row['next_key'],
            (string) $row['origin'],
            $row['seed_version'] === null ? null : (int) $row['seed_version'],
            (int) $row['local_version'],
            (bool) $row['is_active'],
        );
    }

    private function table(): string
    {
        return $this->naming->physical('help');
    }

    private function contextTable(): string
    {
        return $this->naming->physical('help_context');
    }
}
