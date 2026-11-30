<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\ExpressionEvaluatorInterface;
use Xplaya\Core\Access\Contract\NumericAdjusterInterface;
use Xplaya\Core\Access\Meta\RelationType;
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
            ActionType::ForEachRelated => $this->forEachRelated($action, $scope, $context),
            ActionType::Reject => throw new RuleRejectedException((string) $action->message),
        };
    }

    private function createRecord(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        $entity = (string) $action->entity;
        if (!$this->entities->has($entity)) {
            throw new \LogicException(sprintf('createRecord: la entidad "%s" no existe.', $entity));
        }

        $payload = $this->evaluate($action->assignments, $scope, $context);
        $id = $this->dataAccess->create($entity, $payload, $context->actor);

        if ($action->alias !== null) {
            $context->created[$action->alias] = $id;
        }
    }

    private function updateRecord(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        $changes = $this->evaluate($action->assignments, $scope, $context);

        foreach ($this->targets($action, $scope, $context) as [$entity, $id]) {
            $this->dataAccess->update($entity, $id, $changes, $context->actor);
        }

        if ($action->relation === null) {
            $this->refresh($scope, $context);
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

    private function forEachRelated(RuleAction $action, Scope $scope, ExecutionContext $context): void
    {
        $related = $this->related($scope, (string) $action->relation, $action->skipIfMissing, $context);

        foreach ($related['rows'] as $row) {
            $record = $row;
            if ($related['idsOnly']) {
                $record = $this->dataAccess->find($related['entity'], (string) $row['id'], $context->actor)
                    ?? throw new \LogicException(sprintf('No se pudo leer el registro %s#%s de la relación "%s".', $related['entity'], (string) $row['id'], (string) $action->relation));
            }

            $child = new Scope($related['entity'], (string) $row['id'], $record + ['id' => (string) $row['id']]);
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

        $related = $this->related($scope, $action->relation, $action->skipIfMissing, $context);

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
     * just the id. Every other kind goes through relate(), page by page.
     *
     * @return array{entity: string, rows: array<int, array<string, mixed>>, idsOnly: bool}
     */
    private function related(Scope $scope, string $relationName, bool $skipIfMissing, ExecutionContext $context): array
    {
        $meta = $this->entities->get($scope->entityName);
        $relation = $meta->relation($relationName)
            ?? throw new \LogicException(sprintf('La relación "%s" no existe en "%s".', $relationName, $scope->entityName));

        $toOne = $relation->type === RelationType::BelongsTo || $relation->type === RelationType::HasOne;
        $rows = [];

        if ($relation->type === RelationType::BelongsTo) {
            $foreignKey = $scope->record[$relationName . 'Id'] ?? null;
            if ($foreignKey !== null && $foreignKey !== '') {
                $rows[] = ['id' => (string) $foreignKey];
            }
        } elseif ($relation->type === RelationType::LinkParent) {
            throw new \LogicException(sprintf('La relación "%s" es de tipo linkParent, que las reglas todavía no soportan.', $relationName));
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

        return [
            'entity' => $relation->targetEntity,
            'rows' => $rows,
            'idsOnly' => $relation->type === RelationType::BelongsTo,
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
                : $assignment->value;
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
