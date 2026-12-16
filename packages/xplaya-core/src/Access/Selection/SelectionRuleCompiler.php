<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Selection;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Query\QueryFragment;

/**
 * Turns a rule into the SQL predicate the picker and the save-time check
 * both use, so what the picker offers and what a save accepts can never
 * disagree. Parameters are bound, never interpolated.
 */
final class SelectionRuleCompiler
{
    public function compile(EntityMeta $meta, SelectionRule $rule): ?QueryFragment
    {
        $parameters = [];
        $sql = $this->group($meta, $rule->conditions, $parameters);

        return $sql === null ? null : new QueryFragment($sql, $parameters);
    }

    /** @param array<string, mixed> $parameters */
    private function group(EntityMeta $meta, SelectionGroup $group, array &$parameters): ?string
    {
        $parts = [];
        foreach ($group->items as $item) {
            $part = $item instanceof SelectionGroup
                ? $this->group($meta, $item, $parameters)
                : $this->condition($meta, $item, $parameters);
            if ($part !== null) {
                $parts[] = $part;
            }
        }
        if ($parts === []) {
            return null;
        }

        return '(' . implode($group->operator === SelectionGroup::OR ? ' OR ' : ' AND ', $parts) . ')';
    }

    /** @param array<string, mixed> $parameters */
    private function condition(EntityMeta $meta, SelectionCondition $condition, array &$parameters): string
    {
        $field = $meta->fieldByLogicalName($condition->field);
        if ($field === null) {
            // A field removed after the rule was saved can never be satisfied.
            return '(1 = 0)';
        }

        $column = $meta->table . '.' . $meta->columnFor($condition->field);
        $isText = in_array($field->type, [FieldType::String, FieldType::Enum, FieldType::Id], true);
        $bind = static function (string $value) use (&$parameters, $field): string {
            $name = 'selRule' . count($parameters);
            $parameters[$name] = match ($field->type) {
                FieldType::Bool => in_array($value, ['1', 'true'], true) ? 1 : 0,
                default => $value,
            };

            return ':' . $name;
        };

        return match ($condition->operator) {
            SelectionOperator::Equals => sprintf('%s = %s', $column, $bind($condition->values[0] ?? '')),
            SelectionOperator::NotEquals => sprintf('(%s IS NULL OR %s <> %s)', $column, $column, $bind($condition->values[0] ?? '')),
            SelectionOperator::GreaterThan => sprintf('%s > %s', $column, $bind($condition->values[0] ?? '')),
            SelectionOperator::LessThan => sprintf('%s < %s', $column, $bind($condition->values[0] ?? '')),
            SelectionOperator::In => $this->in($column, $condition->values, $bind, false),
            SelectionOperator::NotIn => $this->in($column, $condition->values, $bind, true),
            SelectionOperator::Empty => $isText ? sprintf("(%s IS NULL OR %s = '')", $column, $column) : sprintf('%s IS NULL', $column),
            SelectionOperator::NotEmpty => $isText ? sprintf("(%s IS NOT NULL AND %s <> '')", $column, $column) : sprintf('%s IS NOT NULL', $column),
        };
    }

    /** @param list<string> $values */
    private function in(string $column, array $values, \Closure $bind, bool $negate): string
    {
        if ($values === []) {
            return $negate ? '(1 = 1)' : '(1 = 0)';
        }
        $marks = implode(', ', array_map($bind, $values));

        return $negate
            ? sprintf('(%s IS NULL OR %s NOT IN (%s))', $column, $column, $marks)
            : sprintf('%s IN (%s)', $column, $marks);
    }
}
