<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\SelectionRuleGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Selection\SelectionGroup;
use Xplaya\Core\Access\Selection\SelectionRule;

final class PdoSelectionRuleGateway implements SelectionRuleGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, entity_name, name, conditions, enforce, is_default
             FROM {$this->naming->physical('selection_rule')}
             WHERE deleted = 0 ORDER BY entity_name, name"
        );

        return array_map(fn (array $row): SelectionRule => $this->hydrate($row), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findById(string $id): ?SelectionRule
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, entity_name, name, conditions, enforce, is_default
             FROM {$this->naming->physical('selection_rule')} WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function save(SelectionRule $rule): void
    {
        $table = $this->naming->physical('selection_rule');
        $this->pdo->beginTransaction();
        try {
            if ($rule->isDefault) {
                $clear = $this->pdo->prepare("UPDATE {$table} SET is_default = 0 WHERE entity_name = :entity AND id <> :id");
                $clear->execute(['entity' => $rule->entityName, 'id' => $rule->id]);
            }
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$table} (id, entity_name, name, conditions, enforce, is_default, deleted, created_at, modified_at)
                 VALUES (:id, :entity, :name, :conditions, :enforce, :isDefault, 0, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE
                    name = VALUES(name), conditions = VALUES(conditions),
                    enforce = VALUES(enforce), is_default = VALUES(is_default), modified_at = NOW()"
            );
            $stmt->execute([
                'id' => $rule->id,
                'entity' => $rule->entityName,
                'name' => $rule->name,
                'conditions' => json_encode($rule->conditions->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'enforce' => (int) $rule->enforce,
                'isDefault' => (int) $rule->isDefault,
            ]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function delete(string $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE {$this->naming->physical('selection_rule')} SET deleted = 1, is_default = 0, modified_at = NOW() WHERE id = :id");
        $stmt->execute(['id' => $id]);
        $drop = $this->pdo->prepare("DELETE FROM {$this->naming->physical('selection_rule_relation')} WHERE rule_id = :id");
        $drop->execute(['id' => $id]);
    }

    public function findOverrides(): array
    {
        $stmt = $this->pdo->query("SELECT parent_entity, relation_name, mode, rule_id FROM {$this->naming->physical('selection_rule_relation')}");
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['parent_entity']][$row['relation_name']] = ['mode' => $row['mode'], 'ruleId' => $row['rule_id']];
        }

        return $out;
    }

    public function saveOverrides(string $parentEntity, array $choicesByRelation): void
    {
        $table = $this->naming->physical('selection_rule_relation');
        $delete = $this->pdo->prepare("DELETE FROM {$table} WHERE parent_entity = :parent AND relation_name = :relation");
        $insert = $this->pdo->prepare(
            "INSERT INTO {$table} (parent_entity, relation_name, mode, rule_id, created_at, modified_at)
             VALUES (:parent, :relation, :mode, :ruleId, NOW(), NOW())"
        );
        $this->pdo->beginTransaction();
        try {
            foreach ($choicesByRelation as $relation => $choice) {
                $delete->execute(['parent' => $parentEntity, 'relation' => $relation]);
                if ($choice['mode'] === 'inherit') {
                    continue;
                }
                $insert->execute([
                    'parent' => $parentEntity,
                    'relation' => $relation,
                    'mode' => $choice['mode'],
                    'ruleId' => $choice['mode'] === 'rule' ? $choice['ruleId'] : null,
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): SelectionRule
    {
        $decoded = json_decode((string) $row['conditions'], true);

        return new SelectionRule(
            (string) $row['id'],
            (string) $row['entity_name'],
            (string) $row['name'],
            SelectionGroup::fromArray(is_array($decoded) ? $decoded : []),
            (bool) ((int) $row['enforce']),
            (bool) ((int) $row['is_default']),
        );
    }
}
