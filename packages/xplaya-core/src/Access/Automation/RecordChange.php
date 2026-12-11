<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * One save of one record, as the automation engine sees it.
 *
 * $before and $after are the WHOLE record in logical field names, unmasked:
 * rules run as the system actor on behalf of an administrator, so what a rule
 * may look at is decided by the rule, not by the permissions of whoever
 * happened to save. $before is null for a creation; $after is null for a
 * deletion.
 *
 * $triggerKey identifies this particular save. It is generated once by whoever
 * reports the change and never derived from the data (a timestamp has
 * one-second resolution, so two saves in the same second would look the same
 * and the second one would be skipped as "already run"). A retry of the same
 * save reuses the key it was first run with.
 */
final class RecordChange
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        public readonly string $entityName,
        public readonly string $recordId,
        public readonly ChangeKind $kind,
        public readonly ?array $before,
        public readonly ?array $after,
        public readonly string $triggerKey,
    ) {
        if ($kind === ChangeKind::Created && $after === null) {
            throw new \InvalidArgumentException('A creation needs the record as it was saved ($after).');
        }
        if ($kind === ChangeKind::Updated && ($before === null || $after === null)) {
            throw new \InvalidArgumentException('An update needs the record both before and after ($before and $after).');
        }
        if ($kind === ChangeKind::Scheduled && ($before === null || $after === null)) {
            throw new \InvalidArgumentException('A scheduled look at a record needs the record as it is now, as $before and $after.');
        }
        if ($kind === ChangeKind::Deleted && $before === null) {
            throw new \InvalidArgumentException('A deletion needs the record as it was ($before).');
        }
        if ($triggerKey === '') {
            throw new \InvalidArgumentException('A change needs a trigger key.');
        }
    }

    /**
     * The change as text, to keep with a run so it can be resumed later with
     * the same before and after.
     */
    public function toSnapshot(): string
    {
        return json_encode(
            ['kind' => $this->kind->value, 'before' => $this->before, 'after' => $this->after],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /** The inverse of toSnapshot(); the record and trigger key are the run's own. */
    public static function fromSnapshot(string $snapshot, string $entityName, string $recordId, string $triggerKey): self
    {
        $data = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !isset($data['kind']) || !is_string($data['kind'])) {
            throw new \InvalidArgumentException('The stored snapshot of the change is not valid.');
        }

        return new self(
            $entityName,
            $recordId,
            ChangeKind::from($data['kind']),
            is_array($data['before'] ?? null) ? $data['before'] : null,
            is_array($data['after'] ?? null) ? $data['after'] : null,
            $triggerKey,
        );
    }

    /**
     * The record as it is now - or as it was, when it has just been deleted.
     *
     * @return array<string, mixed>
     */
    public function current(): array
    {
        return ($this->after ?? $this->before ?? []) + ['id' => $this->recordId];
    }

    /**
     * The record as it was before this save. Empty for a creation, so asking
     * for any field of it yields "nothing" instead of failing.
     *
     * @return array<string, mixed>
     */
    public function previous(): array
    {
        return $this->before ?? [];
    }
}
