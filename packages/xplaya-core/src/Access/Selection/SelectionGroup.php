<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Selection;

/** A set of conditions and sub-groups joined by "and" (all) or "or" (any). */
final class SelectionGroup
{
    public const AND = 'and';
    public const OR = 'or';

    public const MAX_DEPTH = 3;
    public const MAX_CONDITIONS = 20;

    /** @param list<SelectionCondition|SelectionGroup> $items */
    public function __construct(
        public readonly string $operator = self::AND,
        public readonly array $items = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $items = [];
        foreach ($this->items as $item) {
            $items[] = $item instanceof self
                ? $item->toArray()
                : ['field' => $item->field, 'operator' => $item->operator->value, 'values' => $item->values];
        }

        return ['op' => $this->operator, 'items' => $items];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $operator = ($data['op'] ?? self::AND) === self::OR ? self::OR : self::AND;
        $items = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['items'])) {
                $items[] = self::fromArray($item);
                continue;
            }
            $op = SelectionOperator::tryFrom((string) ($item['operator'] ?? ''));
            if ($op === null || !isset($item['field'])) {
                continue;
            }
            $items[] = new SelectionCondition(
                (string) $item['field'],
                $op,
                array_values(array_map('strval', (array) ($item['values'] ?? []))),
            );
        }

        return new self($operator, $items);
    }

    public function countConditions(): int
    {
        $total = 0;
        foreach ($this->items as $item) {
            $total += $item instanceof self ? $item->countConditions() : 1;
        }

        return $total;
    }

    public function depth(): int
    {
        $deepest = 0;
        foreach ($this->items as $item) {
            if ($item instanceof self) {
                $deepest = max($deepest, $item->depth());
            }
        }

        return 1 + $deepest;
    }
}
