<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\ExpressionEvaluatorInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * Checks a rule against the entities it talks about: that the entity, its
 * fields and its relations exist, that formulas parse, and that the mode and
 * event make sense together.
 *
 * AutomationRuleParser already checked the SHAPE; this is the other half, the
 * part that needs the schema. It runs when a rule is saved, so a rule that
 * could never work is refused with a message instead of failing, or worse
 * blocking saves, later.
 *
 * Like the parser it reports every problem it finds, each with its path
 * ("actions[1].actions[0].field: ..."), because whoever corrects a rule - a
 * person or an AI agent - advances faster with the whole list.
 *
 * It follows the same "scope" the engine does: every action stands on a
 * record, at first the one that triggered the rule and inside a forEachRelated
 * the related one. Formulas are read against the scope entity; fields being
 * written belong to whichever entity the action targets.
 */
final class AutomationRuleValidator
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly ExpressionEvaluatorInterface $expressions,
        private readonly ?\Xplaya\Core\Access\Contract\ConnectorGatewayInterface $connectors = null,
    ) {
    }

    /**
     * @param array<int, RuleCondition> $conditions
     * @param array<int, RuleAction> $actions
     * @throws InvalidAutomationRuleException
     */
    public function validate(string $entityName, string $event, AutomationMode $mode, array $conditions, array $actions): void
    {
        if (!$this->entities->has($entityName)) {
            throw new InvalidAutomationRuleException([sprintf('entityName: la entidad "%s" no existe.', $entityName)]);
        }

        $meta = $this->entities->get($entityName);
        $issues = [];

        if ($event === 'scheduled') {
            if ($mode !== AutomationMode::Eventual) {
                $issues[] = 'executionMode: una regla programada corre sola, sin un guardado que la espere: debe ser eventual.';
            }
            foreach ($conditions as $i => $condition) {
                if (in_array($condition->operator, [ConditionOperator::Changed, ConditionOperator::NotChanged, ConditionOperator::Was, ConditionOperator::WasNot], true)) {
                    $issues[] = sprintf('conditions[%d]: "%s" compara con un guardado anterior y una regla programada no tiene guardado; usa una condición sobre el valor actual o una fórmula con now().', $i, $condition->operator->value);
                }
            }
        }

        foreach ($conditions as $i => $condition) {
            $this->checkCondition($condition, $meta, "conditions[{$i}]", $issues);
        }

        $aliases = [];
        $this->checkActions($actions, $meta, 'actions', $issues, $aliases);

        if ($event === 'afterDelete' && $mode === AutomationMode::Eventual) {
            foreach ($actions as $i => $action) {
                if ($action->type !== ActionType::CreateRecord) {
                    $issues[] = sprintf(
                        'actions[%d]: una regla eventual de borrado corre cuando el registro ya está borrado y no se puede leer ni modificar; solo puede crear registros. Para el resto, usa el modo atómico.',
                        $i,
                    );
                }
            }
        }

        if ($issues !== []) {
            throw new InvalidAutomationRuleException($issues);
        }
    }

    /** @param array<int, string> $issues */
    private function checkCondition(RuleCondition $condition, EntityMeta $meta, string $path, array &$issues): void
    {
        if ($condition->operator === ConditionOperator::Formula) {
            $this->checkExpression((string) $condition->expression, $meta, "{$path}.expression", $issues);

            return;
        }

        if ($meta->fieldByLogicalName((string) $condition->field) === null) {
            $issues[] = sprintf('%s.field: "%s" no es un campo de %s.', $path, (string) $condition->field, $meta->name);
        }
    }

    /**
     * @param array<int, RuleAction> $actions
     * @param array<int, string> $issues
     * @param array<string, true> $aliases
     */
    private function checkActions(array $actions, EntityMeta $scope, string $path, array &$issues, array &$aliases): void
    {
        foreach ($actions as $i => $action) {
            $here = "{$path}[{$i}]";

            match ($action->type) {
                ActionType::CreateRecord => $this->checkCreate($action, $scope, $here, $issues, $aliases),
                ActionType::UpdateRecord => $this->checkUpdate($action, $scope, $here, $issues),
                ActionType::AdjustField => $this->checkAdjust($action, $scope, $here, $issues),
                ActionType::SumToParent => $this->checkSumToParent($action, $scope, $here, $issues),
                ActionType::ForEachRelated => $this->checkForEach($action, $scope, $here, $issues, $aliases),
                ActionType::AddComment => $this->checkComment($action, $scope, $here, $issues),
                ActionType::LockRecord, ActionType::UnlockRecord => $this->target($action, $scope, $here, $issues),
                ActionType::CallConnector => $this->checkCallConnector($action, $scope, $here, $issues),
                ActionType::Notify => $this->checkNotify($action, $scope, $here, $issues),
                ActionType::Reject => null,
            };
        }
    }

    /**
     * Every formula of the notice (title, body, who) compiles against the
     * rule's entity.
     *
     * @param array<int, string> $issues
     */
    private function checkNotify(RuleAction $action, EntityMeta $scope, string $path, array &$issues): void
    {
        foreach ([[$action->title, 'title'], [$action->comment, 'body']] as [$assignment, $what]) {
            if ($assignment !== null && $assignment->isFormula) {
                $this->checkExpression((string) $assignment->value, $scope, "{$path}.{$what}", $issues);
            }
        }

        $who = $action->notify['usersFormula'] ?? null;
        if ($who !== null) {
            $this->checkExpression($who, $scope, "{$path}.to.usersFormula", $issues);
        }
    }

    /**
     * The connector and operation exist and are active, "params" gives every
     * required parameter and nothing the operation does not declare, each
     * formula compiles against the rule's entity, and "onSuccess" writes only
     * fields of that entity that a rule may change.
     *
     * @param array<int, string> $issues
     */
    private function checkCallConnector(RuleAction $action, EntityMeta $scope, string $path, array &$issues): void
    {
        foreach ([...$action->assignments, ...$action->onSuccess] as $assignment) {
            if ($assignment->isFormula) {
                $this->checkExpression((string) $assignment->value, $scope, "{$path}.params", $issues);
            }
        }

        foreach ($action->onSuccess as $i => $assignment) {
            $field = $scope->fieldByLogicalName($assignment->field);
            if ($field === null) {
                $issues[] = sprintf('%s.onSuccess[%d].field: "%s" no es un campo de %s.', $path, $i, $assignment->field, $scope->name);
            } elseif (!$this->isWritable($field)) {
                $issues[] = sprintf('%s.onSuccess[%d].field: "%s" de %s no se puede modificar desde una regla.', $path, $i, $assignment->field, $scope->name);
            }
        }

        if ($this->connectors === null || $action->connector === null || $action->operation === null) {
            return;
        }

        $connector = $this->connectors->findConnectorByName($action->connector);
        if ($connector === null) {
            $issues[] = sprintf('%s.connector: el conector "%s" no existe.', $path, $action->connector);

            return;
        }
        if (!$connector->isActive) {
            $issues[] = sprintf('%s.connector: el conector "%s" está desactivado.', $path, $action->connector);
        }

        $operation = null;
        foreach ($this->connectors->findOperationsFor($connector->id) as $candidate) {
            if ($candidate->code === $action->operation) {
                $operation = $candidate;
            }
        }
        if ($operation === null) {
            $issues[] = sprintf('%s.operation: el conector "%s" no tiene la operación "%s".', $path, $action->connector, $action->operation);

            return;
        }
        if ($operation->isPull()) {
            $issues[] = sprintf('%s.operation: "%s" es una lectura programada; una regla solo puede pedir operaciones de envío.', $path, $action->operation);

            return;
        }

        $given = array_map(static fn (Assignment $a): string => $a->field, $action->assignments);
        foreach ($given as $name) {
            if ($operation->param($name) === null) {
                $issues[] = sprintf('%s.params: la operación "%s" no tiene el parámetro "%s".', $path, $operation->code, $name);
            }
        }
        foreach ($operation->params as $param) {
            if ($param->required && !in_array($param->name, $given, true)) {
                $issues[] = sprintf('%s.params: falta el parámetro obligatorio "%s" de la operación "%s".', $path, $param->name, $operation->code);
            }
        }
    }

    /**
     * @param array<int, string> $issues
     * @param array<string, true> $aliases
     */
    private function checkCreate(RuleAction $action, EntityMeta $scope, string $path, array &$issues, array &$aliases): void
    {
        $entity = (string) $action->entity;
        if (!$this->entities->has($entity)) {
            $issues[] = sprintf('%s.entity: la entidad "%s" no existe.', $path, $entity);
        } else {
            $this->checkAssignments($action->assignments, $this->entities->get($entity), $scope, $path, $issues);
        }

        $assigned = array_map(static fn (Assignment $a): string => $a->field, $action->assignments);
        foreach ($action->uniqueBy as $i => $name) {
            if (!in_array($name, $assigned, true)) {
                $issues[] = sprintf('%s.uniqueBy[%d]: "%s" tiene que ser uno de los campos que la acción llena en "set".', $path, $i, $name);
            }
        }

        if ($action->uniqueWhileEmpty !== [] && $action->uniqueBy === []) {
            $issues[] = sprintf('%s.uniqueWhileEmpty: solo tiene sentido junto con "uniqueBy".', $path);
        }
        if ($this->entities->has($entity)) {
            $created = $this->entities->get($entity);
            foreach ($action->uniqueWhileEmpty as $i => $name) {
                if ($created->fieldByLogicalName($name) === null) {
                    $issues[] = sprintf('%s.uniqueWhileEmpty[%d]: "%s" no es un campo de %s.', $path, $i, $name, $entity);
                } elseif (in_array($name, $action->uniqueBy, true)) {
                    $issues[] = sprintf('%s.uniqueWhileEmpty[%d]: "%s" ya está en "uniqueBy".', $path, $i, $name);
                }
            }
        }

        if ($action->alias !== null) {
            if (isset($aliases[$action->alias])) {
                $issues[] = sprintf('%s.as: el nombre "%s" ya lo usa otra acción.', $path, $action->alias);
            }
            $aliases[$action->alias] = true;
        }
    }

    /** @param array<int, string> $issues */
    private function checkUpdate(RuleAction $action, EntityMeta $scope, string $path, array &$issues): void
    {
        $target = $this->target($action, $scope, $path, $issues);
        if ($target !== null) {
            $this->checkAssignments($action->assignments, $target, $scope, $path, $issues);
        }

        if ($action->answerBy !== null) {
            $offers = false;
            foreach ($action->assignments as $assignment) {
                $field = $target?->fieldByLogicalName($assignment->field);
                $offers = $offers || ($field !== null && $field->matrixActions);
            }
            if ($target !== null && !$offers) {
                $issues[] = sprintf('%s.answerBy: va en la acción que ofrece los botones, es decir, la que asigna la lista de códigos (por ejemplo {"field": "acciones", "value": ["aprobar", "rechazar"]}). Esta acción no la asigna: muévele answerBy a aquella y deja aquí solo las celdas (label, color, title).', $path);
            }
            if ($action->answerBy['usersFormula'] !== null) {
                $this->checkExpression($action->answerBy['usersFormula'], $scope, "{$path}.answerBy.usersFormula", $issues);
            }
        }
    }

    /** @param array<int, string> $issues */
    private function checkComment(RuleAction $action, EntityMeta $scope, string $path, array &$issues): void
    {
        $target = $this->target($action, $scope, $path, $issues);
        if ($target !== null && !$target->recordsHistory) {
            $issues[] = sprintf('%s: %s no lleva historial, así que no admite comentarios. Enciende su historial o comenta en otra entidad.', $path, $target->name);
        }

        if ($action->comment !== null && $action->comment->isFormula) {
            $this->checkExpression((string) $action->comment->value, $scope, "{$path}.formula", $issues);
        }
    }

    /** @param array<int, string> $issues */
    private function checkAdjust(RuleAction $action, EntityMeta $scope, string $path, array &$issues): void
    {
        $this->checkExpression((string) $action->by, $scope, "{$path}.by", $issues);

        $target = $this->target($action, $scope, $path, $issues);
        if ($target === null) {
            return;
        }

        $field = $target->fieldByLogicalName((string) $action->field);
        if ($field === null) {
            $issues[] = sprintf('%s.field: "%s" no es un campo de %s.', $path, (string) $action->field, $target->name);
        } elseif ($field->type !== FieldType::Int && $field->type !== FieldType::Decimal) {
            $issues[] = sprintf('%s.field: "%s" de %s no es numérico, y solo un campo entero o decimal se puede sumar o restar.', $path, $field->logicalName, $target->name);
        } elseif (!$this->isWritable($field)) {
            $issues[] = sprintf('%s.field: "%s" de %s no se puede modificar desde una regla.', $path, $field->logicalName, $target->name);
        }
    }

    /** @param array<int, string> $issues */
    private function checkSumToParent(RuleAction $action, EntityMeta $scope, string $path, array &$issues): void
    {
        $relation = $scope->relation((string) $action->relation);
        if ($relation !== null && $relation->type !== RelationType::BelongsTo) {
            $issues[] = sprintf('%s.relation: "%s" no apunta a un registro padre; el total se recalcula en el padre de una relación "belongsTo".', $path, (string) $action->relation);

            return;
        }

        if ($action->aggregate !== 'count') {
            $source = $scope->fieldByLogicalName((string) $action->source);
            if ($source === null) {
                $issues[] = sprintf('%s.source: "%s" no es un campo de %s.', $path, (string) $action->source, $scope->name);
            } elseif ($source->type !== FieldType::Int && $source->type !== FieldType::Decimal) {
                $issues[] = sprintf('%s.source: "%s" de %s no es numérico, y solo un campo entero o decimal se puede sumar.', $path, $source->logicalName, $scope->name);
            }
        }

        $parent = $this->target($action, $scope, $path, $issues);
        if ($parent === null) {
            return;
        }

        $field = $parent->fieldByLogicalName((string) $action->field);
        if ($field === null) {
            $issues[] = sprintf('%s.field: "%s" no es un campo de %s.', $path, (string) $action->field, $parent->name);
        } elseif ($field->type !== FieldType::Int && $field->type !== FieldType::Decimal) {
            $issues[] = sprintf('%s.field: "%s" de %s no es numérico.', $path, $field->logicalName, $parent->name);
        } elseif (!$this->isWritable($field)) {
            $issues[] = sprintf('%s.field: "%s" de %s no se puede modificar desde una regla.', $path, $field->logicalName, $parent->name);
        }
    }

    /**
     * @param array<int, string> $issues
     * @param array<string, true> $aliases
     */
    private function checkForEach(RuleAction $action, EntityMeta $scope, string $path, array &$issues, array &$aliases): void
    {
        $target = $this->target($action, $scope, $path, $issues);
        if ($target !== null && $action->where !== null) {
            $this->checkExpression($action->where, $target, "{$path}.where", $issues);
        }
        if ($target !== null) {
            $this->checkActions($action->actions, $target, "{$path}.actions", $issues, $aliases);
        }
    }

    /**
     * The entity an action reaches: the scope itself when it names no relation,
     * otherwise the other end of that relation.
     *
     * @param array<int, string> $issues
     */
    private function target(RuleAction $action, EntityMeta $scope, string $path, array &$issues): ?EntityMeta
    {
        if ($action->relation === null) {
            if ($action->entity !== null) {
                $issues[] = sprintf('%s.entity: solo se indica junto a una relación de tipo linkParent.', $path);
            }

            return $scope;
        }

        $relation = $scope->relation($action->relation);
        if ($relation === null) {
            $issues[] = sprintf('%s.relation: "%s" no es una relación de %s.', $path, $action->relation, $scope->name);

            return null;
        }

        if ($relation->type === RelationType::LinkParent) {
            // The other end can be any entity, so the rule has to say which one
            // it means: that is what its fields are checked against, and the
            // runner skips the action when the record is of another kind.
            if ($action->entity === null) {
                $issues[] = sprintf('%s.entity: "%s" es de tipo linkParent y puede apuntar a cualquier entidad; indica cuál con "entity".', $path, $action->relation);

                return null;
            }

            if (!$this->entities->has($action->entity)) {
                $issues[] = sprintf('%s.entity: la entidad "%s" no existe.', $path, $action->entity);

                return null;
            }

            return $this->entities->get($action->entity);
        }

        if ($action->entity !== null) {
            $issues[] = sprintf('%s.entity: solo se indica con una relación de tipo linkParent.', $path);

            return null;
        }

        if (!$this->entities->has($relation->targetEntity)) {
            $issues[] = sprintf('%s.relation: "%s" apunta a "%s", que no existe.', $path, $action->relation, $relation->targetEntity);

            return null;
        }

        return $this->entities->get($relation->targetEntity);
    }

    /**
     * @param array<int, Assignment> $assignments
     * @param array<int, string> $issues
     */
    private function checkAssignments(array $assignments, EntityMeta $target, EntityMeta $scope, string $path, array &$issues): void
    {
        foreach ($assignments as $i => $assignment) {
            if (str_contains($assignment->field, '.')) {
                $this->checkCellAssignment($assignment, $target, $path, $i, $issues);
                if ($assignment->isFormula) {
                    $this->checkExpression((string) $assignment->value, $scope, "{$path}.set[{$i}].formula", $issues);
                }
                continue;
            }

            $field = $target->fieldByLogicalName($assignment->field);
            if ($field === null) {
                $issues[] = sprintf('%s.set[%d].field: "%s" no es un campo de %s.', $path, $i, $assignment->field, $target->name);
            } elseif (!$this->isWritable($field)) {
                $issues[] = sprintf('%s.set[%d].field: "%s" de %s no se puede modificar desde una regla.', $path, $i, $assignment->field, $target->name);
            } elseif (is_array($assignment->value) && $field->actionsTarget === null && !$field->matrixActions) {
                $issues[] = sprintf('%s.set[%d].value: una lista solo se puede asignar a un campo de botones de acción, y "%s" de %s no lo es.', $path, $i, $assignment->field, $target->name);
            }

            if ($assignment->isFormula) {
                $this->checkExpression((string) $assignment->value, $scope, "{$path}.set[{$i}].formula", $issues);
            }
        }
    }

    /**
     * "acciones.aprobar.valor": one cell of an action matrix, the row picked by its code.
     *
     * @param array<int, string> $issues
     */
    private function checkCellAssignment(Assignment $assignment, EntityMeta $target, string $path, int $i, array &$issues): void
    {
        $parts = explode('.', $assignment->field);
        $field = count($parts) === 3 ? $target->fieldByLogicalName($parts[0]) : null;
        if ($field === null || !$field->matrixActions) {
            $issues[] = sprintf('%s.set[%d].field: "%s" debe tener la forma campo.acción.columna y el campo debe ser una matriz de botones de acción de %s.', $path, $i, $assignment->field, $target->name);

            return;
        }

        $columns = array_map(static fn (\Xplaya\Core\Access\Meta\MatrixColumn $c): string => $c->name, $field->effectiveMatrixColumns());
        if (in_array($parts[2], [\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_CODE, \Xplaya\Core\Access\Meta\MatrixColumn::ACTION_SELECTED], true)) {
            $issues[] = sprintf('%s.set[%d].field: la columna "%s" no se puede modificar desde una regla.', $path, $i, $parts[2]);

            return;
        }
        if (!in_array($parts[2], $columns, true)) {
            $issues[] = sprintf('%s.set[%d].field: la columna "%s" no existe en %s. Agrégala desde Editar campo (por ejemplo "%s,%s"); las columnas actuales son: %s.', $path, $i, $parts[2], $parts[0], $parts[2], ucfirst($parts[2]), implode(', ', $columns));

            return;
        }
        if ($parts[2] === \Xplaya\Core\Access\Meta\MatrixColumn::ACTION_WHO && !$assignment->isFormula && (!is_string($assignment->value) || !\Xplaya\Core\Access\ActionAudience::isValid($assignment->value))) {
            $issues[] = sprintf('%s.set[%d].value: "who" debe ser admins, all, o una lista de role:ID y user:ID separados por coma.', $path, $i);
        }
        if ($parts[2] === \Xplaya\Core\Access\Meta\MatrixColumn::ACTION_COLOR && !$assignment->isFormula && is_string($assignment->value) && $assignment->value !== ''
            && preg_match('/^#[0-9a-fA-F]{6}$/', $assignment->value) !== 1) {
            $issues[] = sprintf('%s.set[%d].value: "%s" debe ser un color hexadecimal, por ejemplo "#2fb344".', $path, $i, $assignment->value);
        }
    }

    private function isWritable(\Xplaya\Core\Access\Meta\FieldDefinition $field): bool
    {
        return $field->visibility === FieldVisibility::Standard;
    }

    /** @param array<int, string> $issues */
    private function checkExpression(string $expression, EntityMeta $scope, string $path, array &$issues): void
    {
        try {
            $this->expressions->validateExpression($expression, $scope);
        } catch (\Throwable $e) {
            $issues[] = sprintf('%s: %s', $path, $e->getMessage());
        }
    }
}
