<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * Turns the JSON a rule is stored as into typed conditions and actions, and
 * rejects anything that is not exactly the documented shape.
 *
 * This is the one definition of the rule format. The engine reads rules through
 * it; the administrator that saves rules and the Setup IA operation that
 * proposes them will validate through it too, so the three can never disagree
 * about what a rule is.
 *
 * It checks SHAPE only: that "operator" is one of the known ones, that an
 * updateRecord has a "set", that a key is spelled right. Whether a field or
 * relation actually exists on an entity needs the entity's metadata, and is
 * checked where that metadata is at hand.
 *
 * It is strict on purpose - an unknown key is an error, not ignored. The
 * format is written by an AI agent as often as by a person, and a misspelled
 * key that is silently dropped turns into a rule that "runs" and does
 * something other than what was meant.
 *
 * Format:
 *
 *   conditions: [
 *     {"field": "status", "operator": "equals",    "value": "Pagada"},
 *     {"field": "status", "operator": "changed"},
 *     {"field": "status", "operator": "was",       "value": "Pagada"},
 *     {"operator": "formula", "expression": "total > 1000"}
 *   ]
 *
 *   actions: [
 *     {"type": "createRecord", "entity": "Task", "uniqueBy": ["caseCode", "assignedUserId", "parentId"], "uniqueWhileEmpty": ["response"], ...},
 *     {"type": "createRecord", "entity": "Salida", "as": "salida",
 *      "set": [{"field": "ventaId", "formula": "id"}, {"field": "estado", "value": "Activa"}]},
 *     {"type": "updateRecord", "relation": "cliente", "set": [{"field": "ultimaCompra", "formula": "fecha"}]},
 *     {"type": "updateRecord", "relation": "parent", "entity": "Venta", "set": [{"field": "estado", "value": "Aprobada"}]},
 *     {"type": "adjustField", "relation": "producto", "field": "stock", "by": "-cantidad"},
 *     {"type": "sumToParent", "relation": "orden", "source": "total", "field": "subTotal"},
 *     {"type": "forEachRelated", "relation": "lineas", "where": "cantidad > 0", "actions": [ ...nested actions... ]},
 *     {"type": "addComment", "relation": "parent", "entity": "Venta", "text": "Aprobada por el área comercial."},
 *     {"type": "addComment", "formula": "'Total: ' ~ total"},
 *     {"type": "reject", "message": "El pedido aún no tiene total."}
 *   ]
 *
 * "ifMissing": "skip" (default "fail") on updateRecord, adjustField and
 * forEachRelated says what to do when a to-one relation has no record.
 */
final class AutomationRuleParser
{
    /** How many forEachRelated can be nested inside one another. */
    public const MAX_DEPTH = 3;

    private const CONDITION_KEYS = ['operator', 'field', 'value', 'expression'];

    private const ACTION_KEYS = [
        'createRecord' => ['type', 'entity', 'set', 'as', 'uniqueBy', 'uniqueWhileEmpty'],
        'updateRecord' => ['type', 'relation', 'entity', 'set', 'ifMissing', 'answerBy'],
        'adjustField' => ['type', 'relation', 'entity', 'field', 'by', 'ifMissing'],
        'sumToParent' => ['type', 'relation', 'source', 'field', 'function', 'ifMissing'],
        'forEachRelated' => ['type', 'relation', 'entity', 'actions', 'ifMissing', 'where'],
        'addComment' => ['type', 'relation', 'entity', 'text', 'formula', 'ifMissing'],
        'lockRecord' => ['type', 'relation', 'entity', 'ifMissing'],
        'unlockRecord' => ['type', 'relation', 'entity', 'ifMissing'],
        'callConnector' => ['type', 'connector', 'operation', 'params', 'onSuccess'],
        'notify' => ['type', 'to', 'title', 'titleFormula', 'text', 'formula', 'email'],
        'reject' => ['type', 'message'],
    ];

    /**
     * @param array<string, mixed> $row A rule as the rule gateway returns it.
     * @throws InvalidAutomationRuleException
     */
    public function parseRule(array $row): AutomationRule
    {
        $issues = [];

        $event = (string) ($row['event'] ?? '');
        if (!in_array($event, AutomationRule::EVENTS, true)) {
            $issues[] = sprintf('event: "%s" no es un evento válido (%s).', $event, implode(', ', AutomationRule::EVENTS));
        }

        $mode = AutomationMode::tryFrom((string) ($row['executionMode'] ?? ''));
        if ($mode === null) {
            $issues[] = sprintf('executionMode: "%s" no es un modo válido (atomic, eventual).', (string) ($row['executionMode'] ?? ''));
        }

        [$conditions, $actions] = $this->collect($row['conditions'] ?? null, $row['actions'] ?? null, $issues);

        if ($issues !== []) {
            throw new InvalidAutomationRuleException($issues);
        }

        return new AutomationRule(
            id: (string) $row['id'],
            name: (string) $row['name'],
            entityName: (string) $row['entityName'],
            event: $event,
            mode: $mode,
            conditions: $conditions,
            actions: $actions,
        );
    }

    /**
     * Just the conditions and actions, for whoever validates a rule before it
     * is saved.
     *
     * @return array{0: array<int, RuleCondition>, 1: array<int, RuleAction>}
     * @throws InvalidAutomationRuleException
     */
    public function parseDefinition(mixed $conditions, mixed $actions): array
    {
        $issues = [];
        $parsed = $this->collect($conditions, $actions, $issues);

        if ($issues !== []) {
            throw new InvalidAutomationRuleException($issues);
        }

        return $parsed;
    }

    /**
     * @param array<int, string> $issues
     * @return array{0: array<int, RuleCondition>, 1: array<int, RuleAction>}
     */
    private function collect(mixed $rawConditions, mixed $rawActions, array &$issues): array
    {
        $conditions = [];
        if (!is_array($rawConditions) || !array_is_list($rawConditions)) {
            $issues[] = 'conditions: debe ser una lista (puede estar vacía).';
        } else {
            foreach ($rawConditions as $i => $raw) {
                $condition = $this->parseCondition($raw, "conditions[{$i}]", $issues);
                if ($condition !== null) {
                    $conditions[] = $condition;
                }
            }
        }

        $actions = [];
        if (!is_array($rawActions) || !array_is_list($rawActions) || $rawActions === []) {
            $issues[] = 'actions: debe ser una lista con al menos una acción.';
        } else {
            $actions = $this->parseActions($rawActions, 'actions', 1, $issues);
        }

        return [$conditions, $actions];
    }

    /** @param array<int, string> $issues */
    private function parseCondition(mixed $raw, string $path, array &$issues): ?RuleCondition
    {
        if (!is_array($raw) || array_is_list($raw)) {
            $issues[] = "{$path}: debe ser un objeto.";

            return null;
        }

        $this->rejectUnknownKeys($raw, self::CONDITION_KEYS, $path, $issues);

        $operator = ConditionOperator::tryFrom((string) ($raw['operator'] ?? ''));
        if ($operator === null) {
            $issues[] = sprintf(
                '%s.operator: "%s" no es un operador válido (%s).',
                $path,
                (string) ($raw['operator'] ?? ''),
                implode(', ', array_map(static fn (ConditionOperator $o): string => $o->value, ConditionOperator::cases())),
            );

            return null;
        }

        $field = null;
        if ($operator->needsField()) {
            $field = $this->requiredString($raw, 'field', $path, $issues);
        } elseif (array_key_exists('field', $raw)) {
            $issues[] = "{$path}: la condición \"formula\" no lleva \"field\".";
        }

        $value = null;
        if ($operator->needsValue()) {
            if (!array_key_exists('value', $raw)) {
                $issues[] = "{$path}.value: falta el valor a comparar.";
            } elseif (is_array($raw['value'])) {
                $issues[] = "{$path}.value: debe ser un texto, un número, un sí/no o nulo.";
            } else {
                $value = $raw['value'];
            }
        } elseif (array_key_exists('value', $raw)) {
            $issues[] = sprintf('%s: el operador "%s" no lleva "value".', $path, $operator->value);
        }

        $expression = null;
        if ($operator === ConditionOperator::Formula) {
            $expression = $this->requiredString($raw, 'expression', $path, $issues);
        } elseif (array_key_exists('expression', $raw)) {
            $issues[] = sprintf('%s: el operador "%s" no lleva "expression".', $path, $operator->value);
        }

        return new RuleCondition($operator, $field, $value, $expression);
    }

    /**
     * @param array<int, mixed> $raw
     * @param array<int, string> $issues
     * @return array<int, RuleAction>
     */
    private function parseActions(array $raw, string $path, int $depth, array &$issues): array
    {
        $actions = [];
        foreach ($raw as $i => $item) {
            $action = $this->parseAction($item, "{$path}[{$i}]", $depth, $issues);
            if ($action !== null) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    /** @param array<int, string> $issues */
    private function parseAction(mixed $raw, string $path, int $depth, array &$issues): ?RuleAction
    {
        if (!is_array($raw) || array_is_list($raw)) {
            $issues[] = "{$path}: debe ser un objeto.";

            return null;
        }

        $type = ActionType::tryFrom((string) ($raw['type'] ?? ''));
        if ($type === null) {
            $issues[] = sprintf(
                '%s.type: "%s" no es un tipo de acción válido (%s).',
                $path,
                (string) ($raw['type'] ?? ''),
                implode(', ', array_map(static fn (ActionType $t): string => $t->value, ActionType::cases())),
            );

            return null;
        }

        $this->rejectUnknownKeys($raw, self::ACTION_KEYS[$type->value], $path, $issues);

        $skipIfMissing = false;
        if (array_key_exists('ifMissing', $raw)) {
            if (!in_array($raw['ifMissing'], ['fail', 'skip'], true)) {
                $issues[] = "{$path}.ifMissing: debe ser \"fail\" o \"skip\".";
            } else {
                $skipIfMissing = $raw['ifMissing'] === 'skip';
            }
        }

        return match ($type) {
            ActionType::CreateRecord => $this->parseCreateRecord($raw, $path, $issues),
            ActionType::UpdateRecord => new RuleAction(
                ActionType::UpdateRecord,
                entity: $this->optionalString($raw, 'entity', $path, $issues),
                relation: $this->optionalString($raw, 'relation', $path, $issues),
                assignments: $this->parseAssignments($raw['set'] ?? null, "{$path}.set", true, $issues),
                skipIfMissing: $skipIfMissing,
                answerBy: $this->parseAnswerBy($raw, $path, $issues),
            ),
            ActionType::AdjustField => new RuleAction(
                ActionType::AdjustField,
                entity: $this->optionalString($raw, 'entity', $path, $issues),
                relation: $this->optionalString($raw, 'relation', $path, $issues),
                field: $this->requiredString($raw, 'field', $path, $issues),
                by: $this->parseBy($raw, $path, $issues),
                skipIfMissing: $skipIfMissing,
            ),
            ActionType::SumToParent => new RuleAction(
                ActionType::SumToParent,
                relation: $this->requiredString($raw, 'relation', $path, $issues),
                field: $this->requiredString($raw, 'field', $path, $issues),
                skipIfMissing: $skipIfMissing,
                source: isset($raw['source']) ? $this->requiredString($raw, 'source', $path, $issues) : null,
                aggregate: $this->parseAggregate($raw, $path, $issues),
            ),
            ActionType::ForEachRelated => $this->parseForEachRelated($raw, $path, $depth, $skipIfMissing, $issues),
            ActionType::AddComment => new RuleAction(
                ActionType::AddComment,
                entity: $this->optionalString($raw, 'entity', $path, $issues),
                relation: $this->optionalString($raw, 'relation', $path, $issues),
                skipIfMissing: $skipIfMissing,
                comment: $this->parseComment($raw, $path, $issues),
            ),
            ActionType::LockRecord, ActionType::UnlockRecord => new RuleAction(
                $type,
                entity: $this->optionalString($raw, 'entity', $path, $issues),
                relation: $this->optionalString($raw, 'relation', $path, $issues),
                skipIfMissing: $skipIfMissing,
            ),
            ActionType::CallConnector => new RuleAction(
                ActionType::CallConnector,
                assignments: $this->parseAssignments($raw['params'] ?? [], "{$path}.params", false, $issues),
                connector: $this->requiredString($raw, 'connector', $path, $issues),
                operation: $this->requiredString($raw, 'operation', $path, $issues),
                onSuccess: $this->parseAssignments($raw['onSuccess'] ?? [], "{$path}.onSuccess", false, $issues),
            ),
            ActionType::Notify => $this->parseNotify($raw, $path, $issues),
            ActionType::Reject => $this->parseReject($raw, $path, $issues),
        };
    }

    /**
     * "to" names who is told (at least one way), "title"/"titleFormula" is the
     * title (exactly one), "text"/"formula" the optional body (at most one).
     *
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     */
    private function parseNotify(array $raw, string $path, array &$issues): RuleAction
    {
        $to = $raw['to'] ?? null;
        $notify = ['assigned' => false, 'users' => [], 'teams' => [], 'roles' => [], 'usersFormula' => null, 'email' => ($raw['email'] ?? false) === true];

        if (array_key_exists('email', $raw) && !is_bool($raw['email'])) {
            $issues[] = "{$path}.email: debe ser true o false.";
        }

        if (!is_array($to) || array_is_list($to)) {
            $issues[] = "{$path}.to: debe ser un objeto con a quién avisar (assigned, users, teams, roles o usersFormula).";
        } else {
            foreach (array_keys($to) as $key) {
                if (!in_array($key, ['assigned', 'users', 'teams', 'roles', 'usersFormula'], true)) {
                    $issues[] = "{$path}.to.{$key}: clave desconocida (use assigned, users, teams, roles o usersFormula).";
                }
            }
            if (array_key_exists('assigned', $to)) {
                if (!is_bool($to['assigned'])) {
                    $issues[] = "{$path}.to.assigned: debe ser true o false.";
                }
                $notify['assigned'] = ($to['assigned'] ?? false) === true;
            }
            foreach (['users', 'teams', 'roles'] as $key) {
                $list = $to[$key] ?? [];
                if (!is_array($list) || !array_is_list($list) || array_filter($list, static fn ($id): bool => !is_string($id) || trim($id) === '') !== []) {
                    $issues[] = "{$path}.to.{$key}: debe ser una lista de ids.";
                    continue;
                }
                $notify[$key] = array_values(array_map('trim', $list));
            }
            if (array_key_exists('usersFormula', $to)) {
                $formula = $to['usersFormula'];
                if (!is_string($formula) || trim($formula) === '') {
                    $issues[] = "{$path}.to.usersFormula: debe ser un texto.";
                } else {
                    $notify['usersFormula'] = trim($formula);
                }
            }
            if (!$notify['assigned'] && $notify['users'] === [] && $notify['teams'] === [] && $notify['roles'] === [] && $notify['usersFormula'] === null) {
                $issues[] = "{$path}.to: indica a quién avisar.";
            }
        }

        $title = null;
        if (array_key_exists('title', $raw) === array_key_exists('titleFormula', $raw)) {
            $issues[] = "{$path}: debe llevar exactamente uno de \"title\" o \"titleFormula\".";
        } elseif (array_key_exists('titleFormula', $raw)) {
            $formula = $this->requiredString($raw, 'titleFormula', $path, $issues);
            $title = $formula === null ? null : new Assignment('', true, $formula);
        } else {
            $text = $this->requiredString($raw, 'title', $path, $issues);
            if ($text !== null && mb_strlen($text) > 190) {
                $issues[] = "{$path}.title: máximo 190 caracteres.";
            }
            $title = $text === null ? null : new Assignment('', false, $text);
        }

        $body = null;
        if (array_key_exists('text', $raw) && array_key_exists('formula', $raw)) {
            $issues[] = "{$path}: use \"text\" o \"formula\" para el detalle, no los dos.";
        } elseif (array_key_exists('text', $raw) || array_key_exists('formula', $raw)) {
            $body = $this->parseComment($raw, $path, $issues);
        }

        return new RuleAction(ActionType::Notify, comment: $body, notify: $notify, title: $title);
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     */
    private function parseCreateRecord(array $raw, string $path, array &$issues): RuleAction
    {
        $alias = $this->optionalString($raw, 'as', $path, $issues);
        if ($alias !== null && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias) !== 1) {
            $issues[] = "{$path}.as: debe empezar con una letra y llevar solo letras, números y guion bajo.";
        }

        return new RuleAction(
            ActionType::CreateRecord,
            entity: $this->requiredString($raw, 'entity', $path, $issues),
            assignments: $this->parseAssignments($raw['set'] ?? null, "{$path}.set", false, $issues),
            alias: $alias,
            uniqueBy: $this->parseUniqueBy($raw['uniqueBy'] ?? null, "{$path}.uniqueBy", $issues),
            uniqueWhileEmpty: $this->parseUniqueBy($raw['uniqueWhileEmpty'] ?? null, "{$path}.uniqueWhileEmpty", $issues),
        );
    }

    /**
     * @param array<int, string> $issues
     * @return array<int, string>
     */
    private function parseUniqueBy(mixed $raw, string $path, array &$issues): array
    {
        if ($raw === null) {
            return [];
        }

        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            $issues[] = "{$path}: debe ser una lista con al menos un nombre de campo.";

            return [];
        }

        $fields = [];
        foreach ($raw as $i => $name) {
            if (!is_string($name) || $name === '') {
                $issues[] = "{$path}[{$i}]: debe ser el nombre de un campo.";
            } elseif (in_array($name, $fields, true)) {
                $issues[] = "{$path}[{$i}]: el campo \"{$name}\" está repetido.";
            } else {
                $fields[] = $name;
            }
        }

        return $fields;
    }

    /**
     * The text of an addComment: exactly one of "text" (literal) or "formula".
     *
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     */
    private function parseComment(array $raw, string $path, array &$issues): ?Assignment
    {
        $hasText = array_key_exists('text', $raw);
        $hasFormula = array_key_exists('formula', $raw);

        if ($hasText === $hasFormula) {
            $issues[] = "{$path}: debe llevar exactamente uno de \"text\" o \"formula\".";

            return null;
        }

        if ($hasFormula) {
            $formula = $this->requiredString($raw, 'formula', $path, $issues);

            return $formula === null ? null : new Assignment('', true, $formula);
        }

        $text = $this->requiredString($raw, 'text', $path, $issues);
        if ($text === null) {
            return null;
        }
        if (mb_strlen($text) > 2000) {
            $issues[] = "{$path}.text: máximo 2000 caracteres.";
        }

        return new Assignment('', false, $text);
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     */
    private function parseReject(array $raw, string $path, array &$issues): RuleAction
    {
        $message = $this->requiredString($raw, 'message', $path, $issues);
        if ($message !== null && mb_strlen($message) > 300) {
            $issues[] = "{$path}.message: máximo 300 caracteres.";
        }

        return new RuleAction(ActionType::Reject, message: $message);
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     */
    private function parseForEachRelated(array $raw, string $path, int $depth, bool $skipIfMissing, array &$issues): RuleAction
    {
        $relation = $this->requiredString($raw, 'relation', $path, $issues);
        $entity = $this->optionalString($raw, 'entity', $path, $issues);

        if ($depth > self::MAX_DEPTH) {
            $issues[] = sprintf('%s: forEachRelated no puede anidarse más de %d niveles.', $path, self::MAX_DEPTH);

            return new RuleAction(ActionType::ForEachRelated, entity: $entity, relation: $relation, skipIfMissing: $skipIfMissing);
        }

        $nested = [];
        if (!isset($raw['actions']) || !is_array($raw['actions']) || !array_is_list($raw['actions']) || $raw['actions'] === []) {
            $issues[] = "{$path}.actions: debe ser una lista con al menos una acción.";
        } else {
            $nested = $this->parseActions($raw['actions'], "{$path}.actions", $depth + 1, $issues);
        }

        $where = null;
        if (array_key_exists('where', $raw)) {
            if (!is_string($raw['where']) || trim($raw['where']) === '') {
                $issues[] = "{$path}.where: debe ser una fórmula (por ejemplo \"ganada\"), leída contra cada registro de la relación.";
            } else {
                $where = trim($raw['where']);
            }
        }

        return new RuleAction(ActionType::ForEachRelated, entity: $entity, relation: $relation, skipIfMissing: $skipIfMissing, actions: $nested, where: $where);
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     * @return ?array{all: bool, roles: array<int, string>, users: array<int, string>, usersFormula: ?string}
     */
    private function parseAnswerBy(array $raw, string $path, array &$issues): ?array
    {
        if (!array_key_exists('answerBy', $raw) || $raw['answerBy'] === null) {
            return null;
        }

        $at = "{$path}.answerBy";
        $value = $raw['answerBy'];
        if (!is_array($value) || array_is_list($value)) {
            $issues[] = "{$at}: debe ser un objeto, por ejemplo {\"roles\": [\"role-gerencia\"]} o {\"all\": true}.";

            return null;
        }
        $this->rejectUnknownKeys($value, ['all', 'roles', 'users', 'usersFormula'], $at, $issues);

        $all = $value['all'] ?? false;
        if (!is_bool($all)) {
            $issues[] = "{$at}.all: debe ser true o false.";
            $all = false;
        }

        $lists = [];
        foreach (['roles', 'users'] as $key) {
            $items = $value[$key] ?? [];
            if (!is_array($items) || !array_is_list($items)) {
                $issues[] = "{$at}.{$key}: debe ser una lista de ids.";
                $items = [];
            }
            foreach ($items as $n => $id) {
                if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) {
                    $issues[] = "{$at}.{$key}[{$n}]: debe ser un id (letras, números, guiones).";
                }
            }
            $lists[$key] = array_values(array_filter($items, 'is_string'));
        }

        $formula = $this->optionalString($value, 'usersFormula', $at, $issues);
        if ($all && ($lists['roles'] !== [] || $lists['users'] !== [] || $formula !== null)) {
            $issues[] = "{$at}: con \"all\": true no se indican roles ni usuarios.";
        }

        return ['all' => $all, 'roles' => $lists['roles'], 'users' => $lists['users'], 'usersFormula' => $formula];
    }

    /**
     * @param array<int, string> $issues
     * @return array<int, Assignment>
     */
    private function parseAssignments(mixed $raw, string $path, bool $nonEmpty, array &$issues): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            $issues[] = "{$path}: debe ser una lista de asignaciones.";

            return [];
        }
        if ($nonEmpty && $raw === []) {
            $issues[] = "{$path}: debe llevar al menos una asignación.";
        }

        $assignments = [];
        $seen = [];
        foreach ($raw as $i => $item) {
            $itemPath = "{$path}[{$i}]";
            if (!is_array($item) || array_is_list($item)) {
                $issues[] = "{$itemPath}: debe ser un objeto con \"field\" y \"value\" o \"formula\".";
                continue;
            }

            $this->rejectUnknownKeys($item, ['field', 'value', 'formula'], $itemPath, $issues);

            $field = $this->requiredString($item, 'field', $itemPath, $issues);
            $hasValue = array_key_exists('value', $item);
            $hasFormula = array_key_exists('formula', $item);

            if ($hasValue === $hasFormula) {
                $issues[] = "{$itemPath}: debe llevar exactamente uno de \"value\" o \"formula\".";
                continue;
            }
            if ($field === null) {
                continue;
            }
            if (isset($seen[$field])) {
                $issues[] = "{$itemPath}.field: el campo \"{$field}\" se asigna más de una vez.";
                continue;
            }
            $seen[$field] = true;

            if ($hasFormula) {
                $formula = $this->requiredString($item, 'formula', $itemPath, $issues);
                if ($formula !== null) {
                    $assignments[] = new Assignment($field, true, $formula);
                }
            } elseif (is_array($item['value'])) {
                if (!$this->isListOfNames($item['value'])) {
                    $issues[] = "{$itemPath}.value: debe ser un texto, un número, un sí/no, nulo o una lista de textos (solo para un campo de botones de acción).";
                } else {
                    $assignments[] = new Assignment($field, false, $item['value']);
                }
            } else {
                $assignments[] = new Assignment($field, false, $item['value']);
            }
        }

        return $assignments;
    }

    private function isListOfNames(array $value): bool
    {
        if ($value === [] || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $name) {
            if (!is_string($name) || $name === '' || str_contains($name, ',')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     */
    private function parseAggregate(array $raw, string $path, array &$issues): string
    {
        $function = $raw['function'] ?? 'sum';
        if (!is_string($function) || !in_array($function, ['sum', 'count', 'avg'], true)) {
            $issues[] = "{$path}.function: debe ser \"sum\", \"count\" o \"avg\".";

            return 'sum';
        }
        if ($function !== 'count' && !isset($raw['source'])) {
            $issues[] = "{$path}.source: indica el campo que se suma (solo \"count\" no lo necesita).";
        }

        return $function;
    }

    /**
     * "by" is an expression, but a bare JSON number is the natural way to
     * write a constant, so a number is accepted and read as its own text.
     *
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     */
    private function parseBy(array $raw, string $path, array &$issues): ?string
    {
        $by = $raw['by'] ?? null;

        if (is_int($by) || is_float($by)) {
            return (string) $by;
        }
        if (!is_string($by) || trim($by) === '') {
            $issues[] = "{$path}.by: falta la expresión (o el número) que se suma; con signo menos para restar.";

            return null;
        }

        return trim($by);
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<int, string> $allowed
     * @param array<int, string> $issues
     */
    private function rejectUnknownKeys(array $raw, array $allowed, string $path, array &$issues): void
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, $allowed, true)) {
                $issues[] = sprintf('%s: la clave "%s" no existe aquí (las válidas son: %s).', $path, (string) $key, implode(', ', $allowed));
            }
        }
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     */
    private function requiredString(array $raw, string $key, string $path, array &$issues): ?string
    {
        $value = $raw[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            $issues[] = "{$path}.{$key}: es obligatorio y debe ser un texto.";

            return null;
        }

        return trim($value);
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<int, string> $issues
     */
    private function optionalString(array $raw, string $key, string $path, array &$issues): ?string
    {
        if (!array_key_exists($key, $raw) || $raw[$key] === null) {
            return null;
        }
        if (!is_string($raw[$key]) || trim($raw[$key]) === '') {
            $issues[] = "{$path}.{$key}: si se indica, debe ser un texto.";

            return null;
        }

        return trim($raw[$key]);
    }
}
