<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\SelectionRuleGatewayInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Selection\SelectionCondition;
use Xplaya\Core\Access\Selection\SelectionGroup;
use Xplaya\Core\Access\Selection\SelectionOperator;
use Xplaya\Core\Access\Selection\SelectionRule;
use Xplaya\Core\Access\Selection\SelectionRules;

/**
 * Validates and stores the selection rules of an entity and the choice each
 * relation makes about them. Rejects with \InvalidArgumentException before
 * touching the gateway, so a bad rule is never half saved.
 */
final class SelectionRuleAdministrator
{
    public function __construct(
        private readonly SelectionRuleGatewayInterface $gateway,
        private readonly EntityMetaProviderInterface $entities,
        private readonly IdGeneratorInterface $ids,
        private readonly SelectionRules $cache,
    ) {
    }

    /** @return list<SelectionRule> */
    public function rulesFor(string $entityName): array
    {
        return array_values(array_filter(
            $this->gateway->findAll(),
            static fn (SelectionRule $rule): bool => $rule->entityName === $entityName,
        ));
    }

    public function find(string $id): ?SelectionRule
    {
        return $this->gateway->findById($id);
    }

    /** Fields a condition can compare, as logical name => type. @return array<string, FieldType> */
    public function comparableFields(string $entityName): array
    {
        $out = [];
        foreach ($this->entity($entityName)->fields as $field) {
            if (SelectionOperator::allowedFor($field->type) === []) {
                continue;
            }
            $out[$field->logicalName] = $field->type;
        }

        return $out;
    }

    public function save(?string $id, string $entityName, string $name, SelectionGroup $conditions, bool $enforce, bool $isDefault): string
    {
        $meta = $this->entity($entityName);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('Escribe un nombre para la regla (hasta 120 caracteres).');
        }
        if ($id !== null) {
            $existing = $this->gateway->findById($id);
            if ($existing === null || $existing->entityName !== $entityName) {
                throw new \LogicException('La regla no existe.');
            }
        }
        foreach ($this->rulesFor($entityName) as $other) {
            if ($other->id !== $id && mb_strtolower($other->name) === mb_strtolower($name)) {
                throw new \InvalidArgumentException('Ya hay otra regla con ese nombre.');
            }
        }
        if ($conditions->isEmpty()) {
            throw new \InvalidArgumentException('Agrega al menos una condición.');
        }
        if ($conditions->depth() > SelectionGroup::MAX_DEPTH) {
            throw new \InvalidArgumentException('Hay demasiados grupos anidados.');
        }
        if ($conditions->countConditions() > SelectionGroup::MAX_CONDITIONS) {
            throw new \InvalidArgumentException('Hay demasiadas condiciones en la regla.');
        }
        $this->assertGroup($meta, $conditions);

        $id ??= $this->ids->generate();
        $this->gateway->save(new SelectionRule($id, $entityName, $name, $conditions, $enforce, $isDefault));
        $this->cache->forget();

        return $id;
    }

    public function delete(string $id): void
    {
        if ($this->gateway->findById($id) === null) {
            throw new \LogicException('La regla no existe.');
        }
        $this->gateway->delete($id);
        $this->cache->forget();
    }

    /** @return array<string, RelationDefinition> relation name => relation the entity picks a target through */
    public function eligibleRelations(string $parentEntity): array
    {
        $out = [];
        foreach ($this->entity($parentEntity)->relations as $relation) {
            // A ManyToMany is only chosen through the generic writer when an
            // administrator declared it; the built-in ones have their own screens.
            if (
                $relation->type === RelationType::BelongsTo
                || ($relation->type === RelationType::ManyToMany && $relation->isManaged)
                || ($relation->type === RelationType::HasMany && $relation->viaTable === null)
            ) {
                $out[$relation->name] = $relation;
            }
        }

        return $out;
    }

    /** @return array<string, array{mode: string, ruleId: ?string}> */
    public function choicesFor(string $parentEntity): array
    {
        return $this->gateway->findOverrides()[$parentEntity] ?? [];
    }

    /** @param array<string, array{mode: string, ruleId: ?string}> $choices relation name => choice, for the eligible relations */
    public function saveChoices(string $parentEntity, array $choices): void
    {
        $eligible = $this->eligibleRelations($parentEntity);
        foreach ($choices as $relationName => $choice) {
            if (!isset($eligible[$relationName])) {
                throw new \InvalidArgumentException(sprintf('"%s" no es una relación en la que se pueda elegir un registro.', $relationName));
            }
            if (!in_array($choice['mode'], ['inherit', 'none', 'rule'], true)) {
                throw new \InvalidArgumentException('Elección no válida.');
            }
            if ($choice['mode'] === 'rule') {
                $rule = $choice['ruleId'] === null ? null : $this->gateway->findById($choice['ruleId']);
                if ($rule === null || $rule->entityName !== $eligible[$relationName]->targetEntity) {
                    throw new \InvalidArgumentException('La regla elegida no corresponde a esa relación.');
                }
            }
        }
        $this->gateway->saveOverrides($parentEntity, $choices);
        $this->cache->forget();
    }

    private function assertGroup(\Xplaya\Core\Access\Meta\EntityMeta $meta, SelectionGroup $group): void
    {
        foreach ($group->items as $item) {
            if ($item instanceof SelectionGroup) {
                if ($item->isEmpty()) {
                    throw new \InvalidArgumentException('Hay un grupo vacío.');
                }
                $this->assertGroup($meta, $item);
                continue;
            }
            $this->assertCondition($meta, $item);
        }
    }

    private function assertCondition(\Xplaya\Core\Access\Meta\EntityMeta $meta, SelectionCondition $condition): void
    {
        $field = $meta->fieldByLogicalName($condition->field);
        if ($field === null) {
            throw new \InvalidArgumentException(sprintf('El campo "%s" no existe.', $condition->field));
        }
        if (!in_array($condition->operator, SelectionOperator::allowedFor($field->type), true)) {
            throw new \InvalidArgumentException(sprintf('La condición elegida no se puede usar con el campo "%s".', $condition->field));
        }
        if (!$condition->operator->needsValues()) {
            return;
        }
        $values = array_values(array_filter($condition->values, static fn (string $v): bool => $v !== ''));
        if ($values === []) {
            throw new \InvalidArgumentException(sprintf('Falta el valor de la condición sobre "%s".', $condition->field));
        }
        foreach ($values as $value) {
            $valid = match ($field->type) {
                FieldType::Bool => in_array($value, ['0', '1'], true),
                FieldType::Int => preg_match('/^-?\d+$/', $value) === 1,
                FieldType::Decimal => is_numeric($value),
                default => true,
            };
            if (!$valid) {
                throw new \InvalidArgumentException(sprintf('El valor "%s" no es válido para el campo "%s".', $value, $condition->field));
            }
        }
    }

    private function entity(string $name): \Xplaya\Core\Access\Meta\EntityMeta
    {
        if (!$this->entities->has($name)) {
            throw new \LogicException(sprintf('No existe la entidad "%s".', $name));
        }

        return $this->entities->get($name);
    }
}
