<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

use Xplaya\Core\Access\ActivityLog;
use Xplaya\Core\Access\Connector\ConnectorOutbox;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\ExpressionEvaluatorInterface;
use Xplaya\Core\Access\Contract\NumericAdjusterInterface;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Notification\Notifier;
use Xplaya\Core\Access\Query\AggregateCriteria;
use Xplaya\Core\Access\Query\AggregateMeasure;
use Xplaya\Core\Access\Query\MeasureFunction;
use Xplaya\Core\Access\Query\QueryCriteria;

/**
 * Executes the actions of a rule, one at a time, through DataAccess as the
 * system actor.
 *
 * Everything an action reads or writes goes through DataAccessInterface and
 * NumericAdjusterInterface, never straight to the database: the permission
 * engine, field rules, audit columns and the entity's own formula all apply to
 * what a rule does exactly as they apply to a person. The only difference is
 * the actor, whose role grants everything.
 *
 * Any failure is thrown, as a plain exception with a message that explains it;
 * AutomationEngine turns it into the rule's failure.
 *
 * Two limits keep a rule from running away, both checked as it goes:
 * $maxActions caps how many actions one run executes (counting each one inside
 * a forEachRelated once per record), and $maxRelatedRecords caps how many
 * records one relation may yield. Going over either is an error, not a silent
 * truncation: a rule that quietly processed half the records would leave the
 * data inconsistent without anyone knowing.
 */
final class ActionRunner
{
    private const PAGE_SIZE = 100;

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly NumericAdjusterInterface $adjuster,
        private readonly EntityMetaProviderInterface $entities,
        private readonly ExpressionEvaluatorInterface $expressions,
        private readonly int $maxActions = 500,
        private readonly int $maxRelatedRecords = 500,
        private readonly ?ActivityLog $activityLog = null,
        private readonly ?ConnectorOutbox $outbox = null,
        private readonly ?Notifier $notifier = null,
    ) {
    }

    public function run(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        if (++$context->actionsRun > $this->maxActions) {
            throw new \LogicException(sprintf('La regla superó el tope de %d acciones por ejecución.', $this->maxActions));
        }

        match ($action->type) {
            ActionType::CreateRecord => $this->createRecord($action, $scope, $context),
            ActionType::UpdateRecord => $this->updateRecord($action, $scope, $context),
            ActionType::AdjustField => $this->adjustField($action, $scope, $context),
            ActionType::SumToParent => $this->sumToParent($action, $scope, $context),
            ActionType::ForEachRelated => $this->forEachRelated($action, $scope, $context),
            ActionType::AddComment => $this->addComment($action, $scope, $context),
            ActionType::LockRecord => $this->setLocked($action, $scope, $context, true),
            ActionType::UnlockRecord => $this->setLocked($action, $scope, $context, false),
            ActionType::CallConnector => $this->callConnector($action, $scope, $context),
            ActionType::Notify => $this->notify($action, $scope, $context),
            ActionType::Reject => throw new RuleRejectedException((string) $action->message),
        };
    }

    /**
     * Queues the call; nothing goes over the network here. The same call for
     * the same record, rule, save and step is queued once, however many times
     * the step is retried.
     */
    private function callConnector(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        if ($this->outbox === null) {
            throw new \LogicException('callConnector: los conectores no están disponibles en esta instalación.');
        }

        $values = $this->evaluate($action->assignments, $scope, $context);
        $onSuccess = array_map(
            static fn (Assignment $a): array => ['field' => $a->field, 'isFormula' => $a->isFormula, 'value' => $a->value],
            $action->onSuccess,
        );
        $key = implode('|', [$context->ruleId, $scope->entityName, $scope->recordId, $context->change->triggerKey, $context->step, $action->connector, $action->operation]);

        $this->outbox->enqueue(
            (string) $action->connector,
            (string) $action->operation,
            $values,
            $context->ruleId !== '' ? $context->ruleId : null,
            $scope->entityName,
            $scope->recordId,
            $onSuccess,
            hash('sha256', $key),
        );
    }

    /**
     * Puts the notice in each recipient's inbox (and queues the e-mail when
     * asked). Nobody to tell - an unassigned record, an empty team - is not an
     * error: the rule simply has nobody to reach this time.
     */
    private function notify(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        if ($this->notifier === null || $action->notify === null || $action->title === null) {
            throw new \LogicException('notify: los avisos no están disponibles en esta instalación.');
        }

        $meta = $this->entities->get($scope->entityName);
        $text = function (Assignment $a) use ($meta, $scope, $context): string {
            $value = $a->isFormula
                ? $this->expressions->evaluateExpression((string) $a->value, $meta, $scope->record, $context->expressionContext())
                : $a->value;

            return is_scalar($value) ? (string) $value : '';
        };

        $users = $action->notify['users'];
        if ($action->notify['assigned']) {
            $assigned = $scope->record['assignedUserId'] ?? null;
            if (is_string($assigned) && $assigned !== '') {
                $users[] = $assigned;
            }
        }
        if ($action->notify['usersFormula'] !== null) {
            $given = $this->expressions->evaluateExpression($action->notify['usersFormula'], $meta, $scope->record, $context->expressionContext());
            foreach (is_array($given) ? $given : [$given] as $id) {
                if (is_scalar($id) && (string) $id !== '') {
                    $users[] = (string) $id;
                }
            }
        }

        $key = implode('|', [$context->ruleId, $scope->entityName, $scope->recordId, $context->change->triggerKey, $context->step, 'notify']);

        $this->notifier->notify(
            $users,
            $action->notify['teams'],
            $action->notify['roles'],
            $text($action->title),
            $action->comment === null ? null : $text($action->comment),
            $scope->entityName,
            $scope->recordId,
            $context->ruleId !== '' ? $context->ruleId : null,
            $key,
            $action->notify['email'],
        );
    }

    private function createRecord(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        $entity = (string) $action->entity;
        if (!$this->entities->has($entity)) {
            throw new \LogicException(sprintf('createRecord: la entidad "%s" no existe.', $entity));
        }

        $payload = $this->evaluate($action->assignments, $scope, $context);

        $existing = $this->existingMatch($entity, $action->uniqueBy, $action->uniqueWhileEmpty, $payload, $context);
        if ($existing !== null) {
            // Silent on purpose: a rule that fires again for the same case is
            // normal, not an error. Later actions that refer to this one by its
            // alias keep working, pointing at the record that was already there.
            if ($action->alias !== null) {
                $context->created[$action->alias] = $existing;
            }

            return;
        }

        $id = $this->dataAccess->create($entity, $payload, $context->actor);

        if ($action->alias !== null) {
            $context->created[$action->alias] = $id;
        }
    }

    /**
     * The id of a record of $entity that counts as the same case as the one
     * about to be created, or null when there is none.
     *
     * It must equal the uniqueBy fields of the payload and, when
     * $whileEmpty names any, have all of those fields empty: a task that was
     * already answered stops blocking a new one. A uniqueBy value that is empty
     * in the payload matches nothing a filter can express, and a guard that
     * cannot compare must not block the creation, so it returns null.
     *
     * @param array<int, string> $uniqueBy
     * @param array<int, string> $whileEmpty
     * @param array<string, mixed> $payload
     */
    private function existingMatch(string $entity, array $uniqueBy, array $whileEmpty, array $payload, ExecutionContext $context): ?string
    {
        if ($uniqueBy === []) {
            return null;
        }

        $filters = [];
        foreach ($uniqueBy as $field) {
            $value = $payload[$field] ?? null;
            if ($value === null || $value === '') {
                return null;
            }

            $filters[$field] = $value;
        }

        $offset = 0;
        do {
            $page = $this->dataAccess->list($entity, new QueryCriteria(filters: $filters, limit: self::PAGE_SIZE, offset: $offset), $context->actor);

            foreach ($page->rows as $row) {
                foreach ($whileEmpty as $field) {
                    if (($row[$field] ?? null) !== null && $row[$field] !== '') {
                        continue 2;
                    }
                }

                return isset($row['id']) ? (string) $row['id'] : null;
            }

            $offset += self::PAGE_SIZE;
        } while ($whileEmpty !== [] && $page->rows !== [] && $offset < min($page->total, $this->maxRelatedRecords));

        return null;
    }

    private function updateRecord(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        $changes = $this->evaluate($action->assignments, $scope, $context);

        foreach ($this->targets($action, $scope, $context) as [$entity, $id]) {
            $withAudience = $this->withAudience($entity, $changes, $action, $scope, $context);
            $this->dataAccess->update($entity, $id, $this->withCellChanges($entity, $id, $withAudience, $context), $context->actor);
        }

        if ($action->relation === null) {
            $this->refresh($scope, $context);
        }
    }

    /**
     * Every button a rule offers leaves with the audience that may answer it
     * (administrators only unless the action says otherwise), written into
     * the button's own row so editing the rule later changes nothing already
     * offered. A cell assignment such as "campo.codigo.who" overrides it for
     * one button.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function withAudience(string $entity, array $changes, RuleAction $action, Scope $scope, ExecutionContext $context): array
    {
        $meta = $this->entities->get($entity);
        $who = null;

        foreach ($changes as $name => $value) {
            $field = str_contains((string) $name, '.') ? null : $meta->fieldByLogicalName((string) $name);
            if ($field === null || !$field->matrixActions || $value === null || $value === '' || $value === []) {
                continue;
            }

            $who ??= $this->audienceFor($action, $scope, $context);
            $rows = \Xplaya\Core\Access\MatrixValue::normalize($field, $value);
            foreach ($rows as $n => $row) {
                if (!is_string($row[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_WHO] ?? null) || $row[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_WHO] === '') {
                    $rows[$n][\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_WHO] = $who;
                }
            }
            $changes[$name] = $rows;
        }

        return $changes;
    }

    private function audienceFor(RuleAction $action, Scope $scope, ExecutionContext $context): string
    {
        $by = $action->answerBy;
        if ($by === null) {
            return \Xplaya\Core\Access\ActionAudience::ADMINS;
        }

        $users = $by['users'];
        if ($by['usersFormula'] !== null) {
            $result = $this->expressions->evaluateExpression($by['usersFormula'], $this->entities->get($scope->entityName), $scope->record, $context->expressionContext());
            foreach (is_array($result) ? $result : [$result] as $id) {
                if (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1) {
                    $users[] = $id;
                }
            }
        }

        // A formula that finds nobody leaves administrators only, never everyone.
        return \Xplaya\Core\Access\ActionAudience::compose($by['all'], $by['roles'], $users);
    }

    /**
     * Turns "matrix.code.column" assignments into a rewrite of the whole matrix
     * with that one cell changed - the rest of the rows stay as they are.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function withCellChanges(string $entity, string $id, array $changes, ExecutionContext $context): array
    {
        $cells = array_filter($changes, static fn (string $name): bool => str_contains($name, '.'), ARRAY_FILTER_USE_KEY);
        if ($cells === []) {
            return $changes;
        }

        $changes = array_diff_key($changes, $cells);
        $record = $this->dataAccess->find($entity, $id, $context->actor);
        foreach ($cells as $path => $value) {
            [$field, $code, $column] = explode('.', $path);
            $rows = $changes[$field] ?? \Xplaya\Core\Access\MatrixValue::decode($record[$field] ?? null);
            $rows = is_array($rows) ? $rows : \Xplaya\Core\Access\MatrixValue::decode($rows);

            $found = false;
            foreach ($rows as $n => $row) {
                if (($row[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_CODE] ?? null) === $code) {
                    $rows[$n][$column] = $value;
                    $found = true;
                }
            }
            if (!$found) {
                throw new \LogicException(sprintf('%s#%s no tiene la acción "%s" en "%s".', $entity, $id, $code, $field));
            }
            $changes[$field] = $rows;
        }

        return $changes;
    }

    private function setLocked(RuleAction $action, Scope $scope, ExecutionContext $context, bool $locked): void
    {
        foreach ($this->targets($action, $scope, $context) as [$entity, $id]) {
            $this->dataAccess->setLocked($entity, $id, $locked, $context->actor);
        }
    }

    private function addComment(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        if ($this->activityLog === null || $action->comment === null) {
            return;
        }

        $text = $action->comment->isFormula
            ? $this->expressions->evaluateExpression((string) $action->comment->value, $this->entities->get($scope->entityName), $scope->record, $context->expressionContext())
            : $action->comment->value;
        $text = is_scalar($text) ? (string) $text : '';

        foreach ($this->targets($action, $scope, $context) as [$entity, $id]) {
            $this->activityLog->recordAutomationComment($this->entities->get($entity), $id, $context->actor, $text);
        }
    }

    private function adjustField(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        $meta = $this->entities->get($scope->entityName);
        $delta = $this->plainDecimal(
            $this->expressions->evaluateExpression((string) $action->by, $meta, $scope->record, $context->expressionContext()),
            (string) $action->by,
        );

        foreach ($this->targets($action, $scope, $context) as [$entity, $id]) {
            $this->adjuster->adjustNumeric($entity, $id, (string) $action->field, $delta, $context->actor);
        }

        if ($action->relation === null) {
            $this->refresh($scope, $context);
        }
    }

    /**
     * Writes into the parent the sum (count, average) of the field over every
     * record that points to it, the one that just changed included. The
     * figure is recomputed from the records, never nudged by a delta, so an
     * edit or a delete cannot leave it off.
     */
    private function sumToParent(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        $function = match ($action->aggregate) {
            'count' => MeasureFunction::Count,
            'avg' => MeasureFunction::Avg,
            default => MeasureFunction::Sum,
        };
        $foreignKey = (string) $action->relation . 'Id';

        // The rules of a deletion run before the record is deleted, so it has
        // to be left out by hand or the parent would keep counting it.
        $change = $context->change;
        $deletedId = $change->kind === ChangeKind::Deleted && $change->entityName === $scope->entityName ? $change->recordId : null;

        foreach ($this->targets($action, $scope, $context) as [$parentEntity, $parentId]) {
            $result = $this->dataAccess->aggregate(
                $scope->entityName,
                new AggregateCriteria(
                    measures: [new AggregateMeasure('total', $function, $function === MeasureFunction::Count ? null : $action->source)],
                    filters: [$foreignKey => $parentId],
                    excludeId: $deletedId,
                ),
                $context->actor,
            );

            $value = $result->totals['total'] ?? null;
            $this->dataAccess->update($parentEntity, $parentId, [(string) $action->field => $value === null ? '0' : (string) $value], $context->actor);
        }
    }

    private function forEachRelated(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        $related = $this->related($scope, (string) $action->relation, $action->skipIfMissing, $context, $action->entity);

        foreach ($related['rows'] as $row) {
            $record = $row;
            if ($related['idsOnly']) {
                $record = $this->dataAccess->find($related['entity'], (string) $row['id'], $context->actor)
                    ?? throw new \LogicException(sprintf('No se pudo leer el registro %s#%s de la relación "%s".', $related['entity'], (string) $row['id'], (string) $action->relation));
            }

            $record += ['id' => (string) $row['id']];
            if ($action->where !== null && !$this->expressions->evaluateExpression($action->where, $this->entities->get($related['entity']), $record, $context->expressionContext())) {
                continue;
            }

            $child = new Scope($related['entity'], (string) $row['id'], $record);
            foreach ($action->actions as $nested) {
                $this->run($nested, $child, $context);
            }
        }
    }

    /**
     * The records an updateRecord or adjustField acts on: the scope record
     * itself, or whatever one relation away from it.
     *
     * @return array<int, array{0: string, 1: string}> [entity, id] pairs
     */
    private function targets(RuleAction $action, Scope $scope, ExecutionContext $context): array
    {
        if ($action->relation === null) {
            return [[$scope->entityName, $scope->recordId]];
        }

        $related = $this->related($scope, $action->relation, $action->skipIfMissing, $context, $action->entity);

        return array_map(
            static fn (array $row): array => [$related['entity'], (string) $row['id']],
            $related['rows'],
        );
    }

    /**
     * The records of one relation of the scope record.
     *
     * A BelongsTo relation is read from the scope record's own foreign key
     * (DataAccess::relate() does not handle that direction): the result holds
     * just the id. A LinkParent relation is read the same way, from the scope
     * record's parentType and parentId: the action names the entity it expects
     * ($expectedEntity), and a record that points at any other kind of parent
     * counts as having none. Every other kind goes through relate(), page by
     * page.
     *
     * @return array{entity: string, rows: array<int, array<string, mixed>>, idsOnly: bool}
     */
    private function related(Scope $scope, string $relationName, bool $skipIfMissing, ExecutionContext $context, ?string $expectedEntity = null): array
    {
        $meta = $this->entities->get($scope->entityName);
        $relation = $meta->relation($relationName)
            ?? throw new \LogicException(sprintf('La relación "%s" no existe en "%s".', $relationName, $scope->entityName));

        $toOne = in_array($relation->type, [RelationType::BelongsTo, RelationType::HasOne, RelationType::LinkParent], true);
        $rows = [];

        if ($relation->type === RelationType::BelongsTo) {
            $foreignKey = $scope->record[$relationName . 'Id'] ?? null;
            if ($foreignKey !== null && $foreignKey !== '') {
                $rows[] = ['id' => (string) $foreignKey];
            }
        } elseif ($relation->type === RelationType::LinkParent) {
            $parentType = $scope->record['parentType'] ?? null;
            $parentId = $scope->record['parentId'] ?? null;
            if ($parentId !== null && $parentId !== '' && $parentType === $expectedEntity) {
                $rows[] = ['id' => (string) $parentId];
            }
        } else {
            $offset = 0;
            do {
                $page = $this->dataAccess->relate(
                    $scope->entityName,
                    $scope->recordId,
                    $relationName,
                    new QueryCriteria(limit: self::PAGE_SIZE, offset: $offset),
                    $context->actor,
                );

                if ($page->total > $this->maxRelatedRecords) {
                    throw new \LogicException(sprintf(
                        'La relación "%s" tiene %d registros, más que el tope de %d por acción.',
                        $relationName,
                        $page->total,
                        $this->maxRelatedRecords,
                    ));
                }

                foreach ($page->rows as $row) {
                    $rows[] = $row;
                }
                $offset += self::PAGE_SIZE;
            } while ($page->rows !== [] && $offset < $page->total);
        }

        if ($rows === [] && $toOne && !$skipIfMissing) {
            throw new \LogicException(sprintf(
                'La relación "%s" de %s está vacía y la acción no admite que lo esté (con "ifMissing": "skip" se omite).',
                $relationName,
                $scope->entityName,
            ));
        }

        $isLinkParent = $relation->type === RelationType::LinkParent;

        return [
            'entity' => $isLinkParent ? (string) $expectedEntity : $relation->targetEntity,
            'rows' => $rows,
            'idsOnly' => $relation->type === RelationType::BelongsTo || $isLinkParent,
        ];
    }

    /**
     * @param array<int, Assignment> $assignments
     * @return array<string, mixed>
     */
    private function evaluate(array $assignments, Scope $scope, ExecutionContext $context): array
    {
        $meta = $this->entities->get($scope->entityName);
        $values = [];

        foreach ($assignments as $assignment) {
            $values[$assignment->field] = $assignment->isFormula
                ? $this->expressions->evaluateExpression((string) $assignment->value, $meta, $scope->record, $context->expressionContext())
                : (is_array($assignment->value) ? implode(',', $assignment->value) : $assignment->value);
        }

        return $values;
    }

    /** Re-reads the scope record after an action changed it, so later expressions see the new values. */
    private function refresh(Scope $scope, ExecutionContext $context): void
    {
        $fresh = $this->dataAccess->find($scope->entityName, $scope->recordId, $context->actor);

        if ($fresh === null) {
            throw new \LogicException(sprintf('No se pudo volver a leer %s#%s después de modificarlo.', $scope->entityName, $scope->recordId));
        }

        $scope->record = $fresh + ['id' => $scope->recordId];
    }

    /** An adjustment must be a plain decimal number, written without scientific notation or float noise. */
    private function plainDecimal(mixed $value, string $expression): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (is_nan($value) || is_infinite($value)) {
                throw new \LogicException(sprintf('"%s" no dio un número válido.', $expression));
            }

            return rtrim(rtrim(number_format($value, 10, '.', ''), '0'), '.');
        }

        if (is_string($value) && preg_match('/^[+-]?\d+(?:\.\d+)?$/D', $value) === 1) {
            return $value;
        }

        throw new \LogicException(sprintf('"%s" tiene que dar un número, y dio %s.', $expression, get_debug_type($value)));
    }
}
