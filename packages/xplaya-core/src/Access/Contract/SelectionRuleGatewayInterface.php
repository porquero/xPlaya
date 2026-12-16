<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Selection\SelectionRule;

/**
 * Reads and writes the selection rules of every entity and the per-relation
 * choice of which one applies (inherit the entity's default, none, or a
 * specific rule).
 */
interface SelectionRuleGatewayInterface
{
    /** @return list<SelectionRule> */
    public function findAll(): array;

    public function findById(string $id): ?SelectionRule;

    /** Inserts or updates. Saving a rule as default clears the flag on the entity's other rules. */
    public function save(SelectionRule $rule): void;

    /** Soft delete; relations that pointed at the rule fall back to inheriting. */
    public function delete(string $id): void;

    /** @return array<string, array<string, array{mode: string, ruleId: ?string}>> parent entity => relation => choice */
    public function findOverrides(): array;

    /**
     * Replaces the choices of one parent entity. A relation whose mode is
     * 'inherit' has no stored row.
     *
     * @param array<string, array{mode: string, ruleId: ?string}> $choicesByRelation
     */
    public function saveOverrides(string $parentEntity, array $choicesByRelation): void;
}
