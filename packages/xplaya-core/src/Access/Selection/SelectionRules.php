<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Selection;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\SelectionRuleGatewayInterface;
use Xplaya\Core\Access\Meta\RelationType;

/** Answers "which selection rule governs choosing a record through this relation", once per request. */
final class SelectionRules
{
    /** @var list<SelectionRule>|null */
    private ?array $rules = null;

    /** @var array<string, array<string, array{mode: string, ruleId: ?string}>>|null */
    private ?array $overrides = null;

    public function __construct(
        private readonly SelectionRuleGatewayInterface $gateway,
        private readonly EntityMetaProviderInterface $entities,
    ) {
    }

    /** Only relations the owner picks a target through (BelongsTo, ManyToMany, foreign-key HasMany) can carry a rule. */
    public function forRelation(string $ownerEntity, string $relationName): ?SelectionRule
    {
        if (!$this->entities->has($ownerEntity)) {
            return null;
        }
        $relation = $this->entities->get($ownerEntity)->relation($relationName);
        $choosesRecords = $relation !== null && (
            $relation->type === RelationType::BelongsTo
            || $relation->type === RelationType::ManyToMany
            || ($relation->type === RelationType::HasMany && $relation->viaTable === null)
        );
        if ($relation === null || !$choosesRecords) {
            return null;
        }

        $this->load();
        $choice = $this->overrides[$ownerEntity][$relationName] ?? ['mode' => 'inherit', 'ruleId' => null];
        if ($choice['mode'] === 'none') {
            return null;
        }
        foreach ($this->rules as $rule) {
            if ($rule->entityName !== $relation->targetEntity) {
                continue;
            }
            if ($choice['mode'] === 'rule' ? $rule->id === $choice['ruleId'] : $rule->isDefault) {
                return $rule;
            }
        }

        return null;
    }

    /** Drops what was read, so the next question sees rules saved meanwhile (long-running processes, tests). */
    public function forget(): void
    {
        $this->rules = null;
        $this->overrides = null;
    }

    private function load(): void
    {
        $this->rules ??= $this->gateway->findAll();
        $this->overrides ??= $this->gateway->findOverrides();
    }
}
