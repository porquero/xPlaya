<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** Where the received data goes: the entity, the fields and the values the administrator chose. */
final class LeadConfig
{
    /** What any channel gives, whatever the business; anything else is a question of the administrator's own. */
    public const DATA = ['name', 'phone', 'email', 'detail', 'campaign', 'origin', 'status', 'summary'];

    /** The data a module fills by itself, so no form question can point to their fields. */
    public const AUTOMATIC = ['detail', 'campaign', 'origin', 'status', 'summary'];

    public const VALUES = ['originForm', 'originFacebook', 'originInstagram', 'statusNew', 'statusDerived'];

    /**
     * @param array<string, string> $fields data => logical field name
     * @param array<string, string> $questions form question => logical field name
     * @param array<string, string> $values one of VALUES => the list value to write
     */
    public function __construct(
        public readonly string $serviceUserId = '',
        public readonly string $entityType = '',
        public readonly string $externalIdField = '',
        public readonly array $fields = [],
        public readonly array $questions = [],
        public readonly array $values = [],
        public readonly string $countryCode = '56',
    ) {
    }

    /** @return list<string> every field a received form may write */
    public function writtenFields(): array
    {
        return array_values(array_unique([...array_values($this->fields), ...array_values($this->questions)]));
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $map = static fn (mixed $value): array => is_array($value) ? array_filter($value, 'is_string') : [];
        $text = static fn (string $key, string $default = ''): string => is_string($data[$key] ?? null) ? $data[$key] : $default;

        return new self(
            $text('serviceUserId'),
            $text('entityType'),
            $text('externalIdField'),
            $map($data['fields'] ?? null),
            $map($data['questions'] ?? null),
            $map($data['values'] ?? null),
            $text('countryCode', '56'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public function isComplete(): bool
    {
        return $this->serviceUserId !== '' && $this->entityType !== '' && $this->externalIdField !== '' && ($this->fields !== [] || $this->questions !== []);
    }
}
