<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Automation\AutomationRule;
use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Automation\ConditionOperator;
use Xplaya\Core\Access\Automation\ActionType;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Core\Access\Automation\RuleAction;
use Xplaya\Core\Access\Automation\RuleCondition;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;

/**
 * The process a rule belongs to, as BPMN 2.0: every active rule that runs at the same
 * moment as it (same entity, same kind of change), in execution order, and the
 * rules of other records that its actions start.
 *
 * It only describes: the diagram carries no positions (the browser lays it
 * out) and nothing here runs a rule.
 */
final class AutomationDiagram
{
    /** How many times a rule may start rules of another record before the drawing stops. */
    private const MAX_CHAIN = 3;

    private const MAX_TEXT = 60;

    private const MOMENTS = [
        'create' => ['afterCreate', 'afterCreateOrUpdate'],
        'update' => ['afterUpdate', 'afterCreateOrUpdate'],
        'delete' => ['afterDelete'],
        'scheduled' => ['scheduled'],
    ];

    /** @var array<int, array<string, mixed>> */
    private array $rules = [];

    /** @var array<string, string> Element id => rule id, of the diagram being built. */
    private array $links = [];

    /** @var array<int, string> Element ids of the rule the diagram is about. */
    private array $highlight = [];

    /** @var array<string, bool> Sub-process id => expanded. */
    private array $subProcesses = [];

    private string $currentId = '';
    private int $sequence = 0;

    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly AutomationRuleParser $parser,
        private readonly Labels $labels,
    ) {
    }

    /** @return array<int, string> The moments a rule of this event takes part in. */
    public static function momentsOf(string $event): array
    {
        return array_keys(array_filter(self::MOMENTS, static fn (array $events): bool => in_array($event, $events, true)));
    }

    /**
     * The rules of one entity and moment in the order they run: the ones inside
     * the save first, then the ones after it, each group by its sort order.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return array<int, array<string, mixed>>
     */
    public static function inOrder(array $rules, string $entityName, string $moment): array
    {
        $found = array_values(array_filter($rules, static fn (array $rule): bool => $rule['entityName'] === $entityName
            && in_array($rule['event'], self::MOMENTS[$moment] ?? [], true)
            && $rule['isActive']));

        usort($found, static fn (array $a, array $b): int => [$a['executionMode'] !== 'atomic', $a['sortOrder'], $a['createdAt'], $a['id']]
            <=> [$b['executionMode'] !== 'atomic', $b['sortOrder'], $b['createdAt'], $b['id']]);

        return $found;
    }

    /**
     * Every rule, grouped with the ones it can run together with: same entity
     * and same kind of change. "Create or update" rules join both kinds in one
     * group; each timetable is a group of its own. Inside a group the order is
     * the execution order.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return array<int, array{entityName: string, moment: string, schedule: string, rules: array<int, array<string, mixed>>}>
     *         moment is create, update, save (both), delete or scheduled.
     */
    public static function groups(array $rules): array
    {
        $saves = [];
        foreach ($rules as $rule) {
            if ($rule['event'] === 'afterCreateOrUpdate') {
                $saves[$rule['entityName']] = true;
            }
        }

        $groups = [];
        foreach ($rules as $rule) {
            $entity = (string) $rule['entityName'];
            $moment = match ($rule['event']) {
                'afterCreate' => isset($saves[$entity]) ? 'save' : 'create',
                'afterUpdate' => isset($saves[$entity]) ? 'save' : 'update',
                'afterCreateOrUpdate' => 'save',
                'afterDelete' => 'delete',
                default => 'scheduled',
            };
            $schedule = $moment === 'scheduled' ? (string) ($rule['schedule'] ?? '') : '';
            $key = $entity . '|' . array_search($moment, ['create', 'save', 'update', 'delete', 'scheduled'], true) . '|' . $schedule;
            $groups[$key] ??= ['entityName' => $entity, 'moment' => $moment, 'schedule' => $schedule, 'rules' => []];
            $groups[$key]['rules'][] = $rule;
        }

        ksort($groups, SORT_STRING | SORT_FLAG_CASE);
        foreach ($groups as &$group) {
            usort($group['rules'], static fn (array $a, array $b): int => [$a['executionMode'] !== 'atomic', $a['sortOrder'], $a['createdAt'], $a['id']]
                <=> [$b['executionMode'] !== 'atomic', $b['sortOrder'], $b['createdAt'], $b['id']]);
        }
        unset($group);

        return array_values($groups);
    }

    /**
     * @param array<string, mixed> $current The rule being edited, as the gateway returns it.
     * @param array<int, array<string, mixed>> $rules Every rule.
     * @return array<int, array{key: string, label: string, xml: string, links: array<string, string>, highlight: array<int, string>, rules: array<int, array{id: string, name: string, atomic: bool}>}>
     */
    public function build(array $current, array $rules): array
    {
        $this->rules = $rules;
        $this->currentId = (string) $current['id'];
        $entity = (string) $current['entityName'];

        $diagrams = [];
        foreach (self::momentsOf((string) $current['event']) as $moment) {
            $found = self::inOrder($rules, $entity, $moment);
            if ($moment === 'scheduled') {
                // Each timetable is its own process.
                $found = array_values(array_filter($found, static fn (array $rule): bool => ($rule['schedule'] ?? null) === ($current['schedule'] ?? null)));
            }

            $this->links = [];
            $this->highlight = [];
            $this->subProcesses = [];
            $this->sequence = 0;

            $label = $this->momentLabel($moment, $entity, (string) ($current['schedule'] ?? ''));
            $diagrams[] = [
                'key' => $moment,
                'label' => $label,
                'xml' => $this->xml($this->process($moment, $label, $entity, $found), $label),
                'links' => $this->links,
                'highlight' => $this->highlight,
                'rules' => array_map(static fn (array $rule): array => [
                    'id' => (string) $rule['id'],
                    'name' => (string) $rule['name'],
                    'atomic' => $rule['executionMode'] === 'atomic',
                ], $found),
            ];
        }

        return $diagrams;
    }

    private function momentLabel(string $moment, string $entity, string $schedule): string
    {
        $name = $this->labels->entity($entity);

        return match ($moment) {
            'create' => sprintf($this->text('diagramaAlCrear', 'Al crear: %s'), $name),
            'update' => sprintf($this->text('diagramaAlModificar', 'Al modificar: %s'), $name),
            'delete' => sprintf($this->text('diagramaAlBorrar', 'Al borrar: %s'), $name),
            default => sprintf($this->text('diagramaProgramada', 'Programada: %s'), $schedule),
        };
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @return array{nodes: array<int, array<string, mixed>>, flows: array<int, array<string, string>>}
     */
    private function process(string $moment, string $label, string $entity, array $rules): array
    {
        $graph = self::graph();
        $definition = match ($moment) {
            'scheduled' => '<timerEventDefinition/>',
            default => '<conditionalEventDefinition><condition xsi:type="tFormalExpression">true</condition></conditionalEventDefinition>',
        };
        $last = $this->node($graph, 'startEvent', $label, $definition);

        $atomic = array_values(array_filter($rules, static fn (array $r): bool => $r['executionMode'] === 'atomic'));
        $eventual = array_values(array_filter($rules, static fn (array $r): bool => $r['executionMode'] !== 'atomic'));

        foreach ([[$atomic, 'transaction', $this->text('diagramaMientrasSeGuarda', 'Mientras se guarda')], [$eventual, 'subProcess', $this->text('diagramaDespuesDeGuardar', 'Después de guardar')]] as [$group, $tag, $title]) {
            if ($group === []) {
                continue;
            }

            $inner = self::graph();
            $step = $this->node($inner, 'startEvent', '');
            $rejects = false;
            foreach ($group as $rule) {
                $box = $this->ruleBox($inner, $rule, [$entity . '|' . $rule['id']], 0, $rejects);
                $this->flow($inner, $step, $box);
                $step = $box;
            }
            $this->flow($inner, $step, $this->node($inner, 'endEvent', ''));

            $container = $this->node($graph, $tag, $title, '', $inner);
            $this->subProcesses[$container] = true;
            $this->flow($graph, $last, $container);
            $last = $container;

            if ($tag === 'transaction' && $rejects) {
                $boundary = $this->node($graph, 'boundaryEvent', '', '<errorEventDefinition/>', null, ' attachedToRef="' . $container . '"');
                $this->flow($graph, $boundary, $this->node($graph, 'endEvent', $this->text('diagramaNoSeGuarda', 'No se guarda')));
            }
        }

        $this->flow($graph, $last, $this->node($graph, 'endEvent', ''));

        return $graph;
    }

    /**
     * One rule as an expanded sub-process named after it: its condition, if it
     * has one, and its actions in order.
     *
     * @param array{nodes: array<int, mixed>, flows: array<int, mixed>} $graph
     * @param array<string, mixed> $row
     * @param array<int, string> $path Rules already drawn above this one, to stop a loop.
     */
    private function ruleBox(array &$graph, array $row, array $path, int $chain, bool &$rejects): string
    {
        $inner = self::graph();
        $entity = (string) $row['entityName'];
        $title = (string) $row['name'];
        if ($chain > 0 && $row['executionMode'] !== 'atomic') {
            $title .= ' (' . mb_strtolower($this->text('diagramaDespuesDeGuardar', 'Después de guardar')) . ')';
        }

        try {
            $rule = $this->parser->parseRule($row);
        } catch (InvalidAutomationRuleException) {
            $rule = null;
        }

        $start = $this->node($inner, 'startEvent', '');
        if ($rule === null) {
            $task = $this->node($inner, 'task', $this->text('diagramaReglaConErrores', 'Regla con errores'));
            $this->flow($inner, $start, $task);
            $this->flow($inner, $task, $this->node($inner, 'endEvent', ''));
        } elseif ($rule->conditions === []) {
            $last = $this->actions($inner, $rule->actions, $entity, $start, $path, $chain, $rejects);
            if ($last !== null) {
                $this->flow($inner, $last, $this->node($inner, 'endEvent', ''));
            }
        } else {
            $gateway = $this->node($inner, 'exclusiveGateway', $this->question($entity, $rule->conditions));
            $this->flow($inner, $start, $gateway);
            // Each path has its own end: joining them made the layout draw the
            // long branch back across its own tasks. "No" is declared first so
            // that it keeps the straight line.
            $this->flow($inner, $gateway, $this->node($inner, 'endEvent', ''), $this->text('diagramaNo', 'No'));
            $last = $this->actions($inner, $rule->actions, $entity, $gateway, $path, $chain, $rejects, $this->text('diagramaSi', 'Sí'));
            if ($last !== null) {
                $this->flow($inner, $last, $this->node($inner, 'endEvent', ''));
            }
        }

        $id = $this->node($graph, 'subProcess', $title, '', $inner);
        $this->subProcesses[$id] = true;
        $this->links[$id] = (string) $row['id'];
        if ($row['id'] === $this->currentId) {
            $this->highlight[] = $id;
        }

        return $id;
    }

    /**
     * Chains the actions after $from. Returns the last element, or null when
     * the path ends in a rejection.
     *
     * @param array{nodes: array<int, mixed>, flows: array<int, mixed>} $graph
     * @param array<int, RuleAction> $actions
     * @param array<int, string> $path
     */
    private function actions(array &$graph, array $actions, string $entity, string $from, array $path, int $chain, bool &$rejects, string $firstLabel = ''): ?string
    {
        foreach ($actions as $action) {
            if ($action->type === ActionType::Reject) {
                $end = $this->node($graph, 'endEvent', $this->short(sprintf($this->text('diagramaRechazar', 'Rechazar: %s'), (string) $action->message)), '<errorEventDefinition/>');
                $this->flow($graph, $from, $end, $firstLabel);
                $rejects = true;

                return null;
            }

            $target = $this->targetOf($action, $entity);

            if ($action->type === ActionType::ForEachRelated) {
                $each = self::graph();
                $start = $this->node($each, 'startEvent', '');
                $last = $this->actions($each, $action->actions, $target ?? $entity, $start, $path, $chain, $rejects);
                if ($last !== null) {
                    $this->flow($each, $last, $this->node($each, 'endEvent', ''));
                }
                $title = sprintf($this->text('diagramaPorCada', 'Por cada: %s'), $target !== null ? $this->labels->entity($target) : (string) $action->relation);
                $id = $this->node($graph, 'subProcess', $title, '<multiInstanceLoopCharacteristics isSequential="true"/>', $each);
                $this->subProcesses[$id] = true;
            } else {
                $tag = in_array($action->type, [ActionType::Notify, ActionType::CallConnector], true) ? 'sendTask' : 'serviceTask';
                $id = $this->node($graph, $tag, $this->short($this->actionName($action, $entity, $target)));
            }

            $this->flow($graph, $from, $id, $firstLabel);
            $firstLabel = '';
            $from = $id;

            if ($target !== null) {
                $from = $this->chained($graph, $action, $target, $from, $path, $chain, $rejects);
            }
        }

        return $from;
    }

    /**
     * Adds, collapsed, the rules that the records written by an action start.
     *
     * @param array{nodes: array<int, mixed>, flows: array<int, mixed>} $graph
     * @param array<int, string> $path
     */
    private function chained(array &$graph, RuleAction $action, string $entity, string $from, array $path, int $chain, bool &$rejects): string
    {
        $moment = match ($action->type) {
            ActionType::CreateRecord => 'create',
            ActionType::UpdateRecord, ActionType::AdjustField, ActionType::SumToParent => 'update',
            default => null,
        };
        if ($moment === null || $chain >= self::MAX_CHAIN) {
            return $from;
        }

        $rules = array_values(array_filter(
            self::inOrder($this->rules, $entity, $moment),
            static fn (array $rule): bool => !in_array($entity . '|' . $rule['id'], $path, true),
        ));
        if ($rules === []) {
            return $from;
        }

        $inner = self::graph();
        $step = $this->node($inner, 'startEvent', '');
        foreach ($rules as $rule) {
            $box = $this->ruleBox($inner, $rule, [...$path, $entity . '|' . $rule['id']], $chain + 1, $rejects);
            $this->flow($inner, $step, $box);
            $step = $box;
        }
        $this->flow($inner, $step, $this->node($inner, 'endEvent', ''));

        $id = $this->node($graph, 'subProcess', sprintf($this->text('diagramaReglasDe', 'Reglas de %s'), $this->labels->entity($entity)), '', $inner);
        $this->subProcesses[$id] = false;
        $this->flow($graph, $from, $id);

        return $id;
    }

    /** The entity an action writes or walks: the rule's own unless it goes through a relation. */
    private function targetOf(RuleAction $action, string $entity): ?string
    {
        if ($action->type === ActionType::CreateRecord) {
            return $action->entity;
        }
        if (in_array($action->type, [ActionType::CallConnector, ActionType::Notify, ActionType::Reject], true)) {
            return null;
        }
        if ($action->entity !== null) {
            return $action->entity;
        }
        if ($action->relation === null) {
            return $entity;
        }

        return $this->entities->has($entity) ? $this->entities->get($entity)->relation($action->relation)?->targetEntity : null;
    }

    private function actionName(RuleAction $action, string $entity, ?string $target): string
    {
        $on = $target ?? $entity;
        $name = $this->labels->entity($on);
        // "actions.open.label" writes a detail of one field: name the field.
        $fields = implode(', ', array_unique(array_map(fn ($a): string => $this->labels->field($on, explode('.', $a->field)[0]), $action->assignments)));

        return match ($action->type) {
            ActionType::CreateRecord => sprintf($this->text('diagramaCrear', 'Crear: %s'), $name),
            ActionType::UpdateRecord => sprintf($this->text('diagramaActualizar', 'Actualizar %s: %s'), $name, $fields),
            ActionType::AdjustField => sprintf($this->text('diagramaAjustar', 'Sumar o restar en %s: %s'), $name, $this->labels->field($on, (string) $action->field)),
            ActionType::SumToParent => sprintf($this->text('diagramaTotalizar', 'Totalizar en %s: %s'), $name, $this->labels->field($on, (string) $action->field)),
            ActionType::AddComment => sprintf($this->text('diagramaComentar', 'Comentar en %s'), $name),
            ActionType::LockRecord => sprintf($this->text('diagramaBloquear', 'Bloquear: %s'), $name),
            ActionType::UnlockRecord => sprintf($this->text('diagramaDesbloquear', 'Desbloquear: %s'), $name),
            ActionType::CallConnector => sprintf($this->text('diagramaEnviarA', 'Enviar a %s'), (string) $action->connector),
            ActionType::Notify => $action->title !== null && !$action->title->isFormula
                ? sprintf($this->text('diagramaAvisar', 'Avisar: %s'), (string) $action->title->value)
                : $this->text('diagramaAvisarPersonas', 'Avisar a personas'),
            default => $action->type->value,
        };
    }

    /** @param array<int, RuleCondition> $conditions */
    private function question(string $entity, array $conditions): string
    {
        $parts = array_map(function (RuleCondition $c) use ($entity): string {
            if ($c->operator === ConditionOperator::Formula) {
                return (string) $c->expression;
            }

            $field = $this->labels->field($entity, (string) $c->field);
            $value = $this->value($entity, (string) $c->field, $c->value);

            return match ($c->operator) {
                ConditionOperator::Equals => "{$field} = {$value}",
                ConditionOperator::NotEquals => "{$field} ≠ {$value}",
                ConditionOperator::Empty => sprintf($this->text('diagramaVacio', '%s vacío'), $field),
                ConditionOperator::NotEmpty => sprintf($this->text('diagramaNoVacio', '%s con dato'), $field),
                ConditionOperator::Changed => sprintf($this->text('diagramaCambio', 'cambió %s'), $field),
                ConditionOperator::NotChanged => sprintf($this->text('diagramaNoCambio', 'no cambió %s'), $field),
                ConditionOperator::Was => sprintf($this->text('diagramaAntesEra', '%s era %s'), $field, $value),
                ConditionOperator::WasNot => sprintf($this->text('diagramaAntesNoEra', '%s no era %s'), $field, $value),
                default => $field,
            };
        }, $conditions);

        return '¿' . $this->short(implode(' ' . $this->text('diagramaY', 'y') . ' ', $parts), 36) . '?';
    }

    private function value(string $entity, string $field, mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? $this->text('diagramaSi', 'Sí') : $this->text('diagramaNo', 'No');
        }
        if ($this->entities->has($entity)) {
            foreach ($this->entities->get($entity)->fields as $definition) {
                foreach ($definition->logicalName === $field ? $definition->enumOptions : [] as $option) {
                    if ($option->value === $value) {
                        return $option->label;
                    }
                }
            }
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    private function text(string $key, string $default): string
    {
        return $this->labels->resolve('Ui.' . $key, $default);
    }

    private function short(string $text, int $max = self::MAX_TEXT): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }

    /** @return array{nodes: array<int, array<string, mixed>>, flows: array<int, array<string, string>>} */
    private static function graph(): array
    {
        return ['nodes' => [], 'flows' => []];
    }

    /**
     * @param array{nodes: array<int, mixed>, flows: array<int, mixed>} $graph
     * @param array{nodes: array<int, mixed>, flows: array<int, mixed>}|null $inner
     */
    private function node(array &$graph, string $tag, string $name, string $extra = '', ?array $inner = null, string $attributes = ''): string
    {
        $id = 'e' . ++$this->sequence;
        $graph['nodes'][] = compact('id', 'tag', 'name', 'extra', 'inner', 'attributes');

        return $id;
    }

    /** @param array{nodes: array<int, mixed>, flows: array<int, mixed>} $graph */
    private function flow(array &$graph, string $from, string $to, string $name = ''): void
    {
        $graph['flows'][] = ['id' => 'f' . ++$this->sequence, 'from' => $from, 'to' => $to, 'name' => $name];
    }

    /** @param array{nodes: array<int, mixed>, flows: array<int, mixed>} $process */
    private function xml(array $process, string $name): string
    {
        $shapes = '';
        foreach ($this->subProcesses as $id => $expanded) {
            $shapes .= sprintf('<bpmndi:BPMNShape id="%1$s_di" bpmnElement="%1$s" isExpanded="%2$s"><dc:Bounds x="0" y="0" width="100" height="80"/></bpmndi:BPMNShape>', $id, $expanded ? 'true' : 'false');
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<definitions xmlns="http://www.omg.org/spec/BPMN/20100524/MODEL" xmlns:bpmndi="http://www.omg.org/spec/BPMN/20100524/DI" xmlns:dc="http://www.omg.org/spec/DD/20100524/DC" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" id="definitions" targetNamespace="urn:xplaya:automation">'
            . '<process id="process" name="' . htmlspecialchars($name, ENT_QUOTES | ENT_XML1, 'UTF-8') . '">' . $this->elements($process) . '</process>'
            . '<bpmndi:BPMNDiagram id="diagram"><bpmndi:BPMNPlane id="plane" bpmnElement="process">' . $shapes . '</bpmndi:BPMNPlane></bpmndi:BPMNDiagram>'
            . '</definitions>';
    }

    /** @param array{nodes: array<int, mixed>, flows: array<int, mixed>} $graph */
    private function elements(array $graph): string
    {
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
        $xml = '';

        foreach ($graph['nodes'] as $node) {
            $body = '';
            foreach (['incoming' => 'to', 'outgoing' => 'from'] as $tag => $end) {
                foreach ($graph['flows'] as $flow) {
                    if ($flow[$end] === $node['id']) {
                        $body .= "<{$tag}>{$flow['id']}</{$tag}>";
                    }
                }
            }
            $body .= $node['extra'] . ($node['inner'] !== null ? $this->elements($node['inner']) : '');
            $xml .= sprintf('<%1$s id="%2$s" name="%3$s"%4$s>%5$s</%1$s>', $node['tag'], $node['id'], $escape($node['name']), $node['attributes'], $body);
        }

        foreach ($graph['flows'] as $flow) {
            $xml .= sprintf('<sequenceFlow id="%s" sourceRef="%s" targetRef="%s" name="%s"/>', $flow['id'], $flow['from'], $flow['to'], $escape($flow['name']));
        }

        return $xml;
    }
}
