<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

use Xplaya\Core\Access\Meta\Autonumber;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Admin\AutomationAdministrator;
use Xplaya\Core\Admin\MenuAdministrator;
use Xplaya\Core\Access\Contract\RolePermissionAdminGatewayInterface;
use Xplaya\Core\Access\Dashboard\DashboardPanel;
use Xplaya\Core\Access\Dashboard\ReportDefinition;
use Xplaya\Core\Access\Dashboard\ReportPanelKind;
use Xplaya\Core\Admin\DashboardAdministrator;
use Xplaya\Core\Admin\PrintTemplateAdministrator;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Admin\ReportPlacementAdministrator;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Ejecuta un plan ya validado, UNA operación por llamada, traduciendo cada
 * operación del catálogo al método público de SchemaSynchronizer que
 * corresponde. No sabe de HTTP ni de sesión: recibe un PlanRun y devuelve el
 * PlanRun con el resultado de la operación que intentó. Quien lo llama
 * (la pantalla, ronda 3) guarda el PlanRun entre llamadas.
 *
 * Antes de cada operación vuelve a validar contra el esquema REAL de ese
 * momento (que ya incluye lo aplicado hasta ahí), así un plan que se validó
 * hace un rato, o que el usuario editó después de un fallo, no ejecuta a ciegas.
 *
 * SchemaSynchronizer es la única puerta hacia la base: este ejecutor no
 * escribe SQL ni toca gateways.
 */
final class SetupPlanExecutor
{
    public function __construct(
        private readonly SchemaSynchronizer $schema,
        private readonly SchemaSnapshotBuilder $snapshots,
        private readonly SetupPlanValidator $validator,
        private readonly MenuAdministrator $menu,
        private readonly AutomationAdministrator $automations,
        private readonly PrintTemplateAdministrator $printTemplates,
        private readonly ReportAdministrator $reports,
        private readonly DashboardAdministrator $dashboards,
        private readonly ReportPlacementAdministrator $placements,
        private readonly RolePermissionAdminGatewayInterface $roles,
    ) {
    }

    /**
     * Intenta la siguiente operación pendiente (o reintenta la fallida) y
     * devuelve el PlanRun actualizado. Si el plan ya terminó, lo devuelve igual.
     */
    public function step(PlanRun $run): PlanRun
    {
        $op = $run->next();
        if ($op === null) {
            return $run;
        }

        $blocking = $this->blockingIssues($run, $op);
        if ($blocking !== []) {
            return $run->withResult(OperationResult::failed($op->id, implode(' ', $blocking)));
        }

        try {
            $this->apply($op, $run->plan->module);
        } catch (\Throwable $e) {
            return $run->withResult(OperationResult::failed($op->id, $e->getMessage() !== '' ? $e->getMessage() : $e::class));
        }

        return $run->withResult(OperationResult::done($op->id, $this->describe($op)));
    }

    /**
     * Valida lo que falta del plan (desde $op en adelante) contra el esquema
     * real y se queda solo con los errores de $op: los de operaciones
     * posteriores se mostrarán cuando les toque, ya con el esquema actualizado.
     *
     * @return array<int, string>
     */
    private function blockingIssues(PlanRun $run, PlanOperation $op): array
    {
        $remaining = [];
        $found = false;
        foreach ($run->plan->operations as $candidate) {
            $found = $found || $candidate->id === $op->id;
            if ($found) {
                $remaining[] = $candidate;
            }
        }

        $plan = new SetupPlan($run->plan->summary, $remaining, $run->plan->assumptions, $run->plan->unsupported, $run->plan->module);
        $issues = $this->validator->validate($plan, $this->snapshots->build());

        $messages = [];
        foreach ($issues as $issue) {
            if ($issue->operationId === $op->id) {
                $messages[] = sprintf('[%s] %s', $issue->code, $issue->message);
            }
        }

        return $messages;
    }

    /** @param array{name: string, icon: string}|null $module */
    private function apply(PlanOperation $op, ?array $module): void
    {
        $a = $op->args;

        switch ($op->op) {
            case 'createEntity':
                $this->schema->createEntity(
                    $op->string('name'),
                    $op->string('table'),
                    supportsOwnScope: $this->bool($a, 'ownScope', true),
                    supportsTeamScope: $this->bool($a, 'teamScope', true),
                    editableByDefault: $this->bool($a, 'editableByDefault', false),
                    label: $this->text($a, 'label'),
                    labelPlural: $this->text($a, 'labelPlural'),
                );
                break;

            case 'enableCustomization':
                $this->schema->enableCustomization($op->string('name'));
                break;

            case 'addField':
                [$type, $format] = $this->fieldType($op->string('type'));
                $isActions = $op->string('type') === 'actions';
                $this->schema->addField(
                    $op->string('entity'),
                    $op->string('name'),
                    $op->string('column'),
                    $type,
                    $this->bool($a, 'nullable', true),
                    defaultValue: $this->text($a, 'default'),
                    isPersonalData: $this->bool($a, 'personalData', false),
                    format: $format,
                    label: $this->text($a, 'label'),
                    labelPlural: $this->text($a, 'labelPlural'),
                    linkTemplate: $this->text($a, 'linkTemplate') !== null ? LinkTemplate::from((string) $this->text($a, 'linkTemplate')) : null,
                    validationPattern: $this->text($a, 'validationPattern'),
                    helpText: $this->text($a, 'helpText'),
                    datePrecision: $this->text($a, 'datePrecision') !== null ? DatePrecision::from((string) $this->text($a, 'datePrecision')) : null,
                    matrixColumns: $isActions ? MatrixColumn::withActionDefaults($this->text($a, 'extraColumns') !== null ? MatrixColumn::parseLines((string) $this->text($a, 'extraColumns')) : []) : [],
                    matrixActions: $isActions,
                );
                if ($op->string('type') === 'autonumber') {
                    $this->schema->setAutonumber(
                        $op->string('entity'),
                        $op->string('name'),
                        $this->text($a, 'autonumberPrefix') ?? '',
                        $this->text($a, 'autonumberPad') !== null ? (int) $this->text($a, 'autonumberPad') : Autonumber::DEFAULT_PAD_LENGTH,
                        $this->text($a, 'autonumberStart') !== null ? (int) $this->text($a, 'autonumberStart') : 1,
                    );
                }
                break;

            case 'addCurrencyField':
                $this->schema->addCurrencyField(
                    $op->string('entity'),
                    $op->string('baseName'),
                    $op->string('baseColumn'),
                    label: $this->text($a, 'label'),
                    labelPlural: $this->text($a, 'labelPlural'),
                    required: $this->bool($a, 'required', false),
                    requiredDefault: $this->text($a, 'requiredDefault'),
                    isPersonalData: $this->bool($a, 'personalData', false),
                    helpText: $this->text($a, 'helpText'),
                );
                break;

            case 'addEnumValue':
                $this->schema->addEnumValue($op->string('entity'), $op->string('field'), $op->string('value'), $op->string('label'));
                break;

            case 'setFieldEnumSource':
                $this->schema->setFieldEnumSource($op->string('entity'), $op->string('field'), $op->string('sourceEntity'));
                break;

            case 'setFieldActions':
                $this->schema->setFieldActionsTarget($op->string('entity'), $op->string('field'), $this->text($a, 'responseField'));
                break;

            case 'setFieldRequired':
                $this->schema->setFieldRequired($op->string('entity'), $op->string('field'), $this->bool($a, 'required', false), $this->text($a, 'requiredDefault'));
                break;

            case 'setFieldReadOnly':
                $this->schema->setFieldReadOnly($op->string('entity'), $op->string('field'), $this->bool($a, 'readOnly', false));
                break;

            case 'setFieldDefaultExpression':
                $this->schema->setFieldDefaultExpression($op->string('entity'), $op->string('field'), $op->string('expression'));
                break;

            case 'setFieldDependencies':
                $this->schema->setFieldDependencies($op->string('entity'), $this->dependencyRules($a));
                break;

            case 'createRelation':
                $this->schema->createRelation($op->string('manyEntity'), $op->string('oneEntity'), $op->string('belongsToName'), $op->string('hasManyName'), $op->string('fkColumn'));
                break;

            case 'createOneToOneRelation':
                $this->schema->createOneToOneRelation($op->string('manyEntity'), $op->string('oneEntity'), $op->string('belongsToName'), $op->string('hasManyName'), $op->string('fkColumn'));
                break;

            case 'createManyToManyRelation':
                $this->schema->createManyToManyRelation($op->string('entityA'), $op->string('nameOnA'), $op->string('entityB'), $op->string('nameOnB'), $op->string('viaTable'));
                break;

            case 'addAutomationRule':
                $this->automations->create(
                    $op->string('name'),
                    $op->string('entity'),
                    $op->string('event'),
                    $this->text($a, 'executionMode') ?? 'atomic',
                    $a['conditions'],
                    $a['actions'],
                    'setupIa',
                    schedule: $this->text($a, 'schedule'),
                    repeatPolicy: $this->text($a, 'repeatPolicy') ?? 'once',
                );
                break;

            case 'setEntityFormula':
                $this->schema->setEntityFormula($op->string('entity'), $op->string('script'));
                break;

            case 'definePrintTemplate':
                $this->printTemplates->create(
                    $op->string('entity'),
                    $op->string('name'),
                    $this->text($a, 'header'),
                    $op->string('body'),
                    $this->text($a, 'footer'),
                    $this->text($a, 'paperSize') ?? 'A4',
                    $this->text($a, 'orientation') ?? 'portrait',
                    25,
                    20,
                    $this->text($a, 'fileName'),
                );
                break;

            case 'defineReport':
                $this->reports->create($op->string('name'), $op->string('entity'), ReportDefinition::fromArray($a));
                break;

            case 'defineDashboard':
                $this->defineDashboard($op);
                break;

            case 'placeReport':
                $this->placements->add($this->reportId($op->string('report')), $op->string('destination'), $op->string('entity'));
                break;

            case 'setListColumns':
                $this->schema->setListColumns($op->string('entity'), $this->columns($a), $this->widths($a));
                break;

            case 'setSmallListColumns':
                $this->schema->setSmallListColumns($op->string('entity'), $this->columns($a), $this->widths($a));
                break;

            case 'setDetailLayout':
                $this->schema->setDetailLayout($op->string('entity'), $this->rows($a));
                break;

            case 'setSmallDetailLayout':
                $this->schema->setSmallDetailLayout($op->string('entity'), $this->rows($a));
                break;

            case 'addEntityToModule':
                if ($module === null) {
                    throw new \LogicException('El plan no declara "modulo".');
                }
                $this->menu->placeEntityInGroup($module['name'], $module['icon'], $op->string('entity'));
                break;

            default:
                throw new \LogicException(sprintf('Operación "%s" sin ejecutor.', $op->op));
        }
    }

    /** @return array{0: FieldType, 1: ?FieldFormat} tipo del plan => tipo interno y formato */
    private function fieldType(string $planType): array
    {
        return match ($planType) {
            'string' => [FieldType::String, null],
            'phone' => [FieldType::String, FieldFormat::Phone],
            'email' => [FieldType::String, FieldFormat::Email],
            'link' => [FieldType::String, FieldFormat::Link],
            'location' => [FieldType::String, FieldFormat::Location],
            'autonumber' => [FieldType::String, FieldFormat::Autonumber],
            'text' => [FieldType::Text, null],
            'int' => [FieldType::Int, null],
            'decimal' => [FieldType::Decimal, null],
            'bool' => [FieldType::Bool, null],
            'date' => [FieldType::Date, null],
            'time' => [FieldType::Time, null],
            'datetime' => [FieldType::DateTime, null],
            'enum' => [FieldType::Enum, null],
            'actions' => [FieldType::Matrix, null],
            'file' => [FieldType::File, null],
            default => throw new \InvalidArgumentException(sprintf('Tipo de campo desconocido "%s".', $planType)),
        };
    }

    /** @param array<string, mixed> $args */
    private function bool(array $args, string $key, bool $default): bool
    {
        return is_bool($args[$key] ?? null) ? $args[$key] : $default;
    }

    /** @param array<string, mixed> $args */
    private function text(array $args, string $key): ?string
    {
        $value = $args[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<int, string>
     */
    private function columns(array $args): array
    {
        return array_values(array_filter($args['columns'] ?? [], 'is_string'));
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, ?string>
     */
    private function widths(array $args): array
    {
        $widths = [];
        foreach (is_array($args['widths'] ?? null) ? $args['widths'] : [] as $field => $width) {
            $widths[(string) $field] = is_string($width) && $width !== '' ? $width : null;
        }

        return $widths;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<int, array{targetField: string, effect: string, controllerField: string, operator: string, values: array<int, string>}>
     */
    private function dependencyRules(array $args): array
    {
        $rules = [];
        foreach (is_array($args['rules'] ?? null) ? $args['rules'] : [] as $rule) {
            $values = [];
            foreach (is_array($rule['values'] ?? null) ? $rule['values'] : [] as $value) {
                $values[] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }

            $rules[] = [
                'targetField' => (string) ($rule['field'] ?? ''),
                'effect' => (string) ($rule['effect'] ?? ''),
                'controllerField' => (string) ($rule['whenField'] ?? ''),
                'operator' => (string) ($rule['operator'] ?? ''),
                'values' => $values,
            ];
        }

        return $rules;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<int, array{cells: array<int, array<string, mixed>>}>
     */
    private function rows(array $args): array
    {
        return array_values(is_array($args['rows'] ?? null) ? $args['rows'] : []);
    }

    /** The id of a saved report, by its name. */
    private function reportId(string $name): string
    {
        foreach ($this->reports->all() as $report) {
            if (mb_strtolower($report->name) === mb_strtolower(trim($name))) {
                return $report->id;
            }
        }

        throw new \InvalidArgumentException(sprintf('No existe el informe "%s".', $name));
    }

    /** Resolves every report and role first, so a name that does not exist leaves nothing half created. */
    private function defineDashboard(PlanOperation $op): void
    {
        $panels = [];
        foreach ((array) ($op->args['panels'] ?? []) as $panel) {
            $panel = (array) $panel;
            $panels[] = [
                'reportId' => $this->reportId((string) ($panel['report'] ?? '')),
                'width' => (int) ($panel['width'] ?? DashboardPanel::DEFAULT_WIDTH),
                'height' => (int) ($panel['height'] ?? DashboardPanel::DEFAULT_HEIGHT),
                'drillDown' => ($panel['drillDown'] ?? false) === true,
            ];
        }

        $roleIds = [];
        foreach ((array) ($op->args['roles'] ?? []) as $wanted) {
            $found = null;
            foreach ($this->roles->listRoles() as $role) {
                if (mb_strtolower($role['name']) === mb_strtolower(trim((string) $wanted)) || $role['id'] === $wanted) {
                    $found = $role['id'];
                    break;
                }
            }
            $roleIds[] = $found ?? throw new \InvalidArgumentException(sprintf('No existe el rol "%s".', (string) $wanted));
        }

        $id = $this->dashboards->create($op->string('name'), $roleIds);
        foreach ($panels as $panel) {
            $this->dashboards->addPanel($id, ReportPanelKind::KIND, ['reportId' => $panel['reportId'], 'drillDown' => $panel['drillDown']], $panel['width'], $panel['height']);
        }
    }

    private function describe(PlanOperation $op): string
    {
        $a = $op->args;
        $s = static fn (string $key): string => isset($a[$key]) && is_string($a[$key]) ? $a[$key] : '';

        return match ($op->op) {
            'createEntity' => sprintf('Entidad "%s" creada.', $s('name')),
            'enableCustomization' => sprintf('"%s" habilitada para personalizar.', $s('name')),
            'addField' => sprintf('Campo "%s" agregado a "%s".', $s('name'), $s('entity')),
            'addCurrencyField' => sprintf('Campo de moneda "%s" agregado a "%s" (con su moneda y su valor convertido).', $s('baseName'), $s('entity')),
            'addEnumValue' => sprintf('Valor "%s" agregado a "%s.%s".', $s('value'), $s('entity'), $s('field')),
            'setFieldEnumSource' => sprintf('"%s.%s" ahora toma sus valores de "%s".', $s('entity'), $s('field'), $s('sourceEntity')),
            'setFieldActions' => isset($a['responseField']) && is_string($a['responseField'])
                ? sprintf('"%s.%s" ahora es una botonera de acciones; la respuesta se guarda en "%s".', $s('entity'), $s('field'), $s('responseField'))
                : sprintf('"%s.%s" vuelve a ser un campo Lista común.', $s('entity'), $s('field')),
            'setFieldRequired' => sprintf('Obligatoriedad de "%s.%s" actualizada.', $s('entity'), $s('field')),
            'setFieldReadOnly' => sprintf('Solo lectura de "%s.%s" actualizado.', $s('entity'), $s('field')),
            'setFieldDefaultExpression' => sprintf('Valor por defecto de "%s.%s" definido.', $s('entity'), $s('field')),
            'setFieldDependencies' => sprintf('Dependencias entre campos de "%s" guardadas.', $s('entity')),
            'createRelation', 'createOneToOneRelation' => sprintf('Relación "%s" entre "%s" y "%s" creada.', $s('belongsToName'), $s('manyEntity'), $s('oneEntity')),
            'createManyToManyRelation' => sprintf('Relación muchos a muchos entre "%s" y "%s" creada.', $s('entityA'), $s('entityB')),
            'setEntityFormula' => sprintf('Fórmula de "%s" guardada.', $s('entity')),
            'addAutomationRule' => sprintf('Regla automática "%s" creada en "%s".', $s('name'), $s('entity')),
            'definePrintTemplate' => sprintf('Plantilla de impresión "%s" creada para "%s".', $s('name'), $s('entity')),
            'defineReport' => sprintf('Informe "%s" creado sobre "%s".', $s('name'), $s('entity')),
            'defineDashboard' => sprintf('Tablero "%s" creado.', $s('name')),
            'placeReport' => sprintf('Informe "%s" colocado en "%s".', $s('report'), $s('entity')),
            'setListColumns' => sprintf('Columnas del listado de "%s" definidas.', $s('entity')),
            'setSmallListColumns' => sprintf('Columnas del listado compacto de "%s" definidas.', $s('entity')),
            'setDetailLayout' => sprintf('Diseño del detalle de "%s" guardado.', $s('entity')),
            'setSmallDetailLayout' => sprintf('Diseño del formulario compacto de "%s" guardado.', $s('entity')),
            'addEntityToModule' => sprintf('"%s" agregada al menú del módulo.', $s('entity')),
            default => 'Operación ejecutada.',
        };
    }
}
