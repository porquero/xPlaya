<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Help;

use Xplaya\Core\Access\Contract\HelpGatewayInterface;
use Xplaya\Core\Access\Help\HelpEntry;

/** A gateway that keeps entries in an array, so the rules can be tested without a base. */
final class InMemoryHelpGateway implements HelpGatewayInterface
{
    /** @var array<string, HelpEntry> By key. */
    public array $entries = [];

    /** @var list<string> */
    public array $roles = ['role-admin', 'role-cashier', 'role-warehouse'];

    public int $saves = 0;

    public function save(HelpEntry $entry): string
    {
        ++$this->saves;
        $id = isset($this->entries[$entry->key]) ? $this->entries[$entry->key]->id : $entry->id;
        $this->entries[$entry->key] = new HelpEntry(
            $id, $entry->key, $entry->title, $entry->summary, $entry->roles, $entry->entryContexts, $entry->steps,
            $entry->sortOrder, $entry->nextKey, $entry->origin, $entry->seedVersion, $entry->localVersion, $entry->isActive,
        );

        return $id;
    }

    public function delete(string $id): void
    {
        foreach ($this->entries as $key => $entry) {
            if ($entry->id === $id) {
                unset($this->entries[$key]);
            }
        }
    }

    public function find(string $id): ?HelpEntry
    {
        foreach ($this->entries as $entry) {
            if ($entry->id === $id) {
                return $entry;
            }
        }

        return null;
    }

    public function findByKey(string $key): ?HelpEntry
    {
        return $this->entries[$key] ?? null;
    }

    public function findAll(): array
    {
        return array_values($this->entries);
    }

    public function findActiveByContexts(array $contexts): array
    {
        return array_values(array_filter($this->entries, static fn (HelpEntry $e): bool => $e->isActive && array_intersect($contexts, $e->contexts()) !== []));
    }

    public function existingRoleIds(array $roleIds): array
    {
        return array_values(array_intersect($roleIds, $this->roles));
    }
}
