<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Automation\AutomationRuleValidator;
use Xplaya\Core\Access\Automation\RuleAction;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\ExpressionEvaluatorInterface;
use Xplaya\Core\Access\Contract\FormulaEvaluatorInterface;
use Xplaya\Core\Access\Contract\PrintTemplateRendererInterface;
use Xplaya\Core\Access\Dashboard\DashboardPanel;
use Xplaya\Core\Access\Dashboard\ReportDefinition;
use Xplaya\Core\Access\Dashboard\ReportPlacement;
use Xplaya\Core\Access\Exception\FormulaException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldEnumOption;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Print\PrintTemplate;
use Xplaya\Core\Access\Query\DateGranularity;
use Xplaya\Core\Admin\DashboardAdministrator;
use Xplaya\Core\Admin\PrintTemplateAdministrator;
use Xplaya\Core\Admin\ReportAdministrator;

/**
 * Revisa un plan YA bien formado (SetupPlanParser cubrió V1-V4) contra la
 * foto del esquema, sin tocar la base: recorre las operaciones en orden
 * sobre un SimulatedSchema, de modo que cada una se valide contra lo que
 * las anteriores habrían creado. Cubre V5-V15 del contrato
 * (docs/setup-ia-contrato-del-plan.md).
 *
 * Una operación con errores NO aplica su efecto a la simulación; para no
 * llenar la pantalla de errores en cascada, lo que depende de algo que
 * ya falló se omite en silencio (la causa raíz ya está reportada).
 */
final class SetupPlanValidator
{
    public const MAX_OPERATIONS = 60;
    public const MAX_NEW_ENTITIES = 10;

    private const RE_ENTITY = '/^[A-Z][A-Za-z0-9]{0,63}$/';
    private const RE_PHYSICAL = '/^[a-z][a-z0-9_]{0,47}$/';
    private const RE_LOGICAL = '/^[a-z][A-Za-z0-9]{0,63}$/';
    private const RE_WIDTH = '/^\d+(?:\.\d+)?(?:px|%)$/';

    private const RESERVED_COLUMNS = ['id', 'created_at', 'modified_at', 'created_by_id', 'modified_by_id', 'deleted', 'assigned_user_id'];
    private const RESERVED_NAMES = ['id', 'createdAt', 'modifiedAt', 'createdById', 'modifiedById', 'deleted', 'assignedUserId'];

    /** Tipo de campo del plan => [tipo interno, formato]. */
    private const FIELD_TYPES = [
        'string' => ['string', null],
        'phone' => ['string', 'phone'],
        'email' => ['string', 'email'],
        'link' => ['string', 'url'],
        'location' => ['string', 'location'],
        'autonumber' => ['string', 'autonumber'],
        'text' => ['text', null],
        'int' => ['int', null],
        'decimal' => ['decimal', null],
        'bool' => ['bool', null],
        'date' => ['date', null],
        'time' => ['time', null],
        'datetime' => ['datetime', null],
        'enum' => ['enum', null],
        'actions' => ['matrix', null],
        'file' => ['file', null],
    ];

    private const LINK_TEMPLATES = ['mailto', 'tel', 'url', 'whatsapp'];
    private const DATE_PRECISIONS = ['full', 'month'];

    /** @var array<int, PlanIssue> */
    private array $issues = [];

    /** @var array<string, string> entidad => id de la operación fallida que la crea */
    private array $poisonedEntities = [];

    /** @var array<string, string> "Entidad.miembro" => id de la operación fallida que lo crea */
    private array $poisonedMembers = [];

    /** @var array<string, string> entidad => id de la operación que la habilita más adelante */
    private array $laterEnables = [];

    /** @var array<string, string> entidad => id de la operación que ya la agregó al módulo */
    private array $placedInModule = [];

    /** @var array<string, array<string, true>> entidad => nombres (en minúscula) de las plantillas de impresión que el plan ya define */
    private array $printTemplates = [];

    /** @var array<string, string> nombre del informe (en minúscula) => entidad, de los que el plan ya define */
    private array $reports = [];

    /** @var array<string, true> nombres (en minúscula) de los tableros que el plan ya define */
    private array $dashboards = [];

    /** @var array{name: string, icon: string}|null */
    private ?array $module = null;

    public function __construct(
        private readonly FormulaEvaluatorInterface $formulas,
        private readonly ExpressionEvaluatorInterface $expressions,
        private readonly AutomationRuleParser $ruleParser = new AutomationRuleParser(),
        private readonly ?PrintTemplateRendererInterface $printRenderer = null,
        private readonly ?ReportAdministrator $reportAdmin = null,
        private readonly ?\Xplaya\Core\Access\Contract\ScheduleCalculatorInterface $schedules = null,
        private readonly ?\Xplaya\Core\Access\Contract\ConnectorGatewayInterface $connectors = null,
    ) {
    }

    /** @return array<int, PlanIssue> */
    public function validate(SetupPlan $plan, SchemaSnapshot $snapshot): array
    {
        $this->issues = [];
        $this->poisonedEntities = [];
        $this->poisonedMembers = [];
        $this->laterEnables = [];
        $this->placedInModule = [];
        $this->printTemplates = [];
        $this->reports = [];
        $this->dashboards = [];
        $this->module = $plan->module;

        $sim = SimulatedSchema::fromSnapshot($snapshot);

        if (count($plan->operations) > self::MAX_OPERATIONS) {
            $this->plan('V15', sprintf('El plan tiene %d operaciones y el máximo es %d. Divídelo en dos planes.', count($plan->operations), self::MAX_OPERATIONS));
        }

        $newEntities = 0;
        foreach ($plan->operations as $op) {
            if ($op->op === 'createEntity') {
                ++$newEntities;
                $sim->planEntity($op->string('name'), $op->id);
            }
            if ($op->op === 'enableCustomization') {
                $this->laterEnables[$op->string('name')] ??= $op->id;
            }
        }
        if ($newEntities > self::MAX_NEW_ENTITIES) {
            $this->plan('V15', sprintf('El plan crea %d entidades nuevas y el máximo es %d.', $newEntities, self::MAX_NEW_ENTITIES));
        }

        foreach ($plan->operations as $op) {
            $before = count($this->issues);

            match ($op->op) {
                'createEntity' => $this->createEntity($op, $sim),
                'enableCustomization' => $this->enableCustomization($op, $sim),
                'addField' => $this->addField($op, $sim),
                'addCurrencyField' => $this->addCurrencyField($op, $sim),
                'addEnumValue' => $this->addEnumValue($op, $sim),
                'setFieldEnumSource' => $this->setFieldEnumSource($op, $sim),
                'setFieldRequired' => $this->setFieldRequired($op, $sim),
                'setFieldDefaultExpression' => $this->setFieldDefaultExpression($op, $sim),
                'setFieldReadOnly' => $this->setFieldReadOnly($op, $sim),
                'setFieldActions' => $this->setFieldActions($op, $sim),
                'setFieldDependencies' => $this->fieldDependencies($op, $sim),
                'createRelation' => $this->createRelation($op, $sim, false),
                'createOneToOneRelation' => $this->createRelation($op, $sim, true),
                'createManyToManyRelation' => $this->createManyToMany($op, $sim),
                'setEntityFormula' => $this->setEntityFormula($op, $sim),
                'addAutomationRule' => $this->addAutomationRule($op, $sim),
                'definePrintTemplate' => $this->definePrintTemplate($op, $sim),
                'defineReport' => $this->defineReport($op, $sim),
                'defineDashboard' => $this->defineDashboard($op),
                'placeReport' => $this->placeReport($op, $sim),
                'setListColumns', 'setSmallListColumns' => $this->listColumns($op, $sim),
                'setDetailLayout', 'setSmallDetailLayout' => $this->detailLayout($op, $sim),
                'addEntityToModule' => $this->addEntityToModule($op, $sim),
                default => null,
            };

            if (count($this->issues) > $before) {
                $this->markFailed($op);
            }
        }

        return $this->issues;
    }

    // ---------------------------------------------------------------- entidades

    private function createEntity(PlanOperation $op, SimulatedSchema $sim): void
    {
        $name = $op->string('name');
        $table = $op->string('table');

        $ok = $this->format($op, 'name', $name, self::RE_ENTITY, 'Mayúscula inicial y solo letras o dígitos, p. ej. "Producto"');
        $ok = $this->format($op, 'table', $table, self::RE_PHYSICAL, 'minúsculas, dígitos y "_", empezando por letra, p. ej. "producto"') && $ok;

        if ($ok && $sim->has($name)) {
            $ok = $this->fail($op, 'V7', sprintf('La entidad "%s" ya existe.', $name));
        }
        if ($ok && $sim->hasTable($table)) {
            $ok = $this->fail($op, 'V7', sprintf('La tabla "%s" ya está en uso por otra entidad, una relación o el sistema.', $table));
        }

        if (!$ok) {
            return;
        }

        $sim->addEntity($name, $table, $this->bool($op, 'ownScope', true), $this->bool($op, 'teamScope', true));
    }

    private function enableCustomization(PlanOperation $op, SimulatedSchema $sim): void
    {
        $name = $op->string('name');
        if (!$this->requireEntity($op, $sim, $name, 'name')) {
            return;
        }
        if (!$sim->isCodeDefined($name)) {
            $this->fail($op, 'V6', sprintf('"%s" no es una entidad de código: las entidades creadas desde xPlaya ya son personalizables y no necesitan esta operación.', $name));

            return;
        }
        if ($sim->isCustomizable($name)) {
            $this->fail($op, 'V6', sprintf('"%s" ya está habilitada para personalizar.', $name));

            return;
        }

        $sim->openCustomization($name);
    }

    // -------------------------------------------------------------------- campos

    private function addField(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $name = $op->string('name');
        $column = $op->string('column');
        $uiType = $op->string('type');

        $ok = $this->requireCustomizable($op, $sim, $entity);
        $ok = $this->format($op, 'name', $name, self::RE_LOGICAL, 'minúscula inicial en camelCase, p. ej. "precioCosto"') && $ok;
        $ok = $this->format($op, 'column', $column, self::RE_PHYSICAL, 'minúsculas, dígitos y "_", p. ej. "precio_costo"') && $ok;

        if (!isset(self::FIELD_TYPES[$uiType])) {
            $ok = $this->fail($op, 'V10', sprintf('Tipo de campo desconocido "%s". Permitidos: %s.', $uiType, implode(', ', array_keys(self::FIELD_TYPES))));
        }

        if ($ok && $sim->has($entity)) {
            $ok = $this->checkNewMember($op, $sim, $entity, $name, $column);
        }

        $ok = $this->fieldOptions($op, $uiType, $ok);

        if (!$ok) {
            return;
        }

        [$type, $format] = self::FIELD_TYPES[$uiType];
        $sim->addField($entity, $sim->newField($name, $column, $type, $format, $this->bool($op, 'nullable', true)));
        if ($uiType === 'actions') {
            $sim->setMatrixActions($entity, $name, [...MatrixColumn::actionBase(), ...MatrixColumn::withActionDefaults($this->extraColumns($op) ?? [])]);
        }
    }

    /**
     * The extra columns of an "actions" field, read the way the screen reads
     * them; null (with the issue recorded) when they are not valid.
     *
     * @return ?list<MatrixColumn>
     */
    private function extraColumns(PlanOperation $op): ?array
    {
        if (!$op->has('extraColumns') || trim($op->string('extraColumns')) === '') {
            return [];
        }

        try {
            $columns = MatrixColumn::parseLines($op->string('extraColumns'));
        } catch (\InvalidArgumentException $e) {
            $this->fail($op, 'V10', '"extraColumns": ' . $e->getMessage());

            return null;
        }

        $base = array_map(static fn (MatrixColumn $c): string => $c->name, MatrixColumn::actionBase());
        foreach ($columns as $column) {
            if (in_array($column->name, $base, true)) {
                $this->fail($op, 'V10', sprintf('"extraColumns": la columna "%s" ya viene incluida (code, label y selected se agregan solas).', $column->name));

                return null;
            }
        }
        if (count(MatrixColumn::withActionDefaults($columns)) + count($base) > MatrixColumn::MAX_COLUMNS) {
            $this->fail($op, 'V10', sprintf('"extraColumns": máximo %d columnas en total, contando code, label y selected.', MatrixColumn::MAX_COLUMNS));

            return null;
        }

        return $columns;
    }

    /** Reglas V9 y V10: nulabilidad, defaults y opciones que dependen del tipo. */
    private function fieldOptions(PlanOperation $op, string $uiType, bool $ok): bool
    {
        if (!isset(self::FIELD_TYPES[$uiType])) {
            return $ok;
        }

        $nullable = $this->bool($op, 'nullable', true);
        $default = $op->has('default') ? $op->string('default') : null;
        $internal = self::FIELD_TYPES[$uiType][0];

        if ($internal === 'text' && !$nullable) {
            $ok = $this->fail($op, 'V9', 'Un campo "text" no puede ser obligatorio (NOT NULL): la base no admite valor por defecto en columnas de texto largo. Déjalo nullable o usa "string".');
        }
        if ($internal === 'file' && !$nullable) {
            $ok = $this->fail($op, 'V9', 'Un campo "file" siempre es anulable: guarda solo el id del archivo subido.');
        }
        if ($internal === 'matrix' && !$nullable) {
            $ok = $this->fail($op, 'V9', 'Un campo "actions" siempre se crea nullable: sus botones los ofrece una regla después.');
        }
        if ($op->has('extraColumns')) {
            if ($uiType !== 'actions') {
                $ok = $this->fail($op, 'V10', '"extraColumns" solo aplica a campos de tipo "actions".');
            } elseif ($this->extraColumns($op) === null) {
                $ok = false;
            }
        }
        if (in_array($internal, ['text', 'enum', 'matrix', 'file'], true) && $default !== null) {
            $ok = $this->fail($op, 'V9', sprintf('Un campo "%s" no puede tener "default" al crearlo.', $uiType));
        }
        if ($internal === 'enum' && !$nullable) {
            $ok = $this->fail($op, 'V9', 'Un campo "enum" siempre se crea nullable: sus valores se cargan después de crearlo.');
        }
        if (!$nullable && $default === null && !in_array($internal, ['text', 'enum', 'matrix', 'file'], true)) {
            $ok = $this->fail($op, 'V9', 'Un campo con "nullable": false necesita un "default" explícito.');
        }
        if ($default !== null && !$this->defaultFitsType($internal, $default)) {
            $ok = $this->fail($op, 'V9', sprintf('El "default" "%s" no corresponde a un campo "%s".', $default, $uiType));
        }

        if ($op->has('linkTemplate')) {
            if ($uiType !== 'link') {
                $ok = $this->fail($op, 'V10', '"linkTemplate" solo aplica a campos de tipo "link".');
            } elseif (!in_array($op->string('linkTemplate'), self::LINK_TEMPLATES, true)) {
                $ok = $this->fail($op, 'V10', sprintf('"linkTemplate" debe ser uno de: %s.', implode(', ', self::LINK_TEMPLATES)));
            }
        } elseif ($uiType === 'link') {
            $ok = $this->fail($op, 'V10', 'Un campo "link" necesita "linkTemplate" (' . implode(', ', self::LINK_TEMPLATES) . ').');
        }

        if ($op->has('datePrecision')) {
            if ($uiType !== 'date') {
                $ok = $this->fail($op, 'V10', '"datePrecision" solo aplica a campos de tipo "date".');
            } elseif (!in_array($op->string('datePrecision'), self::DATE_PRECISIONS, true)) {
                $ok = $this->fail($op, 'V10', sprintf('"datePrecision" debe ser uno de: %s.', implode(', ', self::DATE_PRECISIONS)));
            }
        }

        if ($op->has('validationPattern')) {
            $pattern = $op->string('validationPattern');
            if (!in_array($uiType, ['string', 'phone', 'email', 'link', 'text'], true)) {
                $ok = $this->fail($op, 'V10', '"validationPattern" solo aplica a campos de texto.');
            } elseif (mb_strlen($pattern) > 255) {
                $ok = $this->fail($op, 'V10', '"validationPattern" no puede superar 255 caracteres.');
            } elseif (@preg_match('#' . $pattern . '#u', '') === false) {
                $ok = $this->fail($op, 'V10', '"validationPattern" no es una expresión regular válida.');
            }
        }

        if ($uiType === 'autonumber') {
            if (!$nullable || $default !== null) {
                $ok = $this->fail($op, 'V9', 'Un campo "autonumber" siempre es anulable y no lleva "default": el sistema pone el folio al crear el registro.');
            }
            if ($op->has('autonumberPrefix') && !\Xplaya\Core\Access\Meta\Autonumber::isValidPrefix($op->string('autonumberPrefix'))) {
                $ok = $this->fail($op, 'V10', sprintf('"autonumberPrefix" admite letras, números y - _ . / (máximo %d caracteres).', \Xplaya\Core\Access\Meta\Autonumber::MAX_PREFIX_LENGTH));
            }
            if ($op->has('autonumberPad') && (preg_match('/^\d{1,2}$/', $op->string('autonumberPad')) !== 1 || (int) $op->string('autonumberPad') > \Xplaya\Core\Access\Meta\Autonumber::MAX_PAD_LENGTH)) {
                $ok = $this->fail($op, 'V10', sprintf('"autonumberPad" son los dígitos del número, de 0 a %d, escritos como texto (por ejemplo "6").', \Xplaya\Core\Access\Meta\Autonumber::MAX_PAD_LENGTH));
            }
            if ($op->has('autonumberStart') && (preg_match('/^\d{1,15}$/', $op->string('autonumberStart')) !== 1 || (int) $op->string('autonumberStart') < 1)) {
                $ok = $this->fail($op, 'V10', '"autonumberStart" es el primer número que se asignará (1 o más), escrito como texto (por ejemplo "2167").');
            }
        } elseif ($op->has('autonumberPrefix') || $op->has('autonumberPad') || $op->has('autonumberStart')) {
            $ok = $this->fail($op, 'V10', '"autonumberPrefix", "autonumberPad" y "autonumberStart" solo aplican a campos de tipo "autonumber".');
        }

        if ($op->has('helpText') && mb_strlen($op->string('helpText')) > 500) {
            $ok = $this->fail($op, 'V10', '"helpText" no puede superar 500 caracteres.');
        }

        return $ok;
    }

    private function defaultFitsType(string $internal, string $default): bool
    {
        return match ($internal) {
            'int' => preg_match('/^-?\d+$/', $default) === 1,
            'decimal' => is_numeric($default),
            'bool' => in_array($default, ['0', '1'], true),
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $default) === 1,
            'time' => preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $default) === 1,
            'datetime' => preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $default) === 1,
            default => true,
        };
    }

    private function addCurrencyField(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $base = $op->string('baseName');
        $column = $op->string('baseColumn');

        $ok = $this->requireCustomizable($op, $sim, $entity);
        $ok = $this->format($op, 'baseName', $base, self::RE_LOGICAL, 'minúscula inicial en camelCase, p. ej. "precioVenta"') && $ok;
        $ok = $this->format($op, 'baseColumn', $column, self::RE_PHYSICAL, 'minúsculas, dígitos y "_", p. ej. "precio_venta"') && $ok;

        if (!$sim->has('Moneda')) {
            $ok = $this->fail($op, 'V6', 'Un campo de moneda necesita la entidad "Moneda", que no existe en este sistema.');
        }

        $moneda = $base . 'MonedaId';
        $convertido = $base . 'Convertido';
        $monedaCol = $this->snake($moneda);
        $convertidoCol = $this->snake($convertido);

        if ($ok && $sim->has($entity)) {
            $ok = $this->checkNewMember($op, $sim, $entity, $base, $column);
            $ok = $this->checkNewMember($op, $sim, $entity, $moneda, $monedaCol) && $ok;
            $ok = $this->checkNewMember($op, $sim, $entity, $convertido, $convertidoCol) && $ok;
            if ($column === $monedaCol || $column === $convertidoCol) {
                $ok = $this->fail($op, 'V7', sprintf('La columna "%s" choca con una de las columnas que este campo crea solo.', $column));
            }
        }

        if ($op->has('helpText') && mb_strlen($op->string('helpText')) > 500) {
            $ok = $this->fail($op, 'V10', '"helpText" no puede superar 500 caracteres.');
        }

        if (!$ok) {
            return;
        }

        $sim->addField($entity, $sim->newField($base, $column, 'decimal', null, true));
        $enum = $sim->newField($moneda, $monedaCol, 'enum', null, true);
        $enum['enumSource'] = 'Moneda';
        $sim->addField($entity, $enum);
        $sim->addField($entity, $sim->newField($convertido, $convertidoCol, 'decimal', null, true, true));

        if ($this->bool($op, 'required', false)) {
            $sim->setRequired($entity, $base, true);
        }

        $line = sprintf('%s: related("%s") ? %s * related("%s")[\'tasaConversion\'] : null', $convertido, $moneda, $base, $moneda);
        $existing = $sim->formula($entity);
        $sim->setFormula($entity, $existing === null ? $line : rtrim($existing) . "\n" . $line);
    }

    private function addEnumValue(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $fieldName = $op->string('field');
        $value = $op->string('value');
        $label = $op->string('label');

        $field = $this->requireField($op, $sim, $entity, $fieldName);
        if ($field === null) {
            return;
        }

        $ok = true;
        if (($field['type'] ?? null) !== 'enum') {
            $ok = $this->fail($op, 'V11', sprintf('"%s.%s" no es un campo "enum"; solo estos aceptan valores.', $entity, $fieldName));
        } elseif (($field['enumSource'] ?? null) !== null) {
            $ok = $this->fail($op, 'V11', sprintf('"%s.%s" toma sus valores de la entidad "%s"; un campo no puede tener valores propios y entidad fuente a la vez.', $entity, $fieldName, $field['enumSource']));
        } else {
            foreach ($field['enumValues'] ?? [] as $existing) {
                if (($existing['value'] ?? null) === $value) {
                    $ok = $this->fail($op, 'V11', sprintf('El valor "%s" ya existe en "%s.%s".', $value, $entity, $fieldName));
                    break;
                }
            }
        }

        if (trim($value) === '' || mb_strlen($value) > 100) {
            $ok = $this->fail($op, 'V11', '"value" no puede estar vacío ni superar 100 caracteres.');
        }
        if (trim($label) === '' || mb_strlen($label) > 255) {
            $ok = $this->fail($op, 'V11', '"label" no puede estar vacío ni superar 255 caracteres.');
        }

        if ($ok) {
            $sim->addEnumValue($entity, $fieldName, $value, $label);
        }
    }

    private function setFieldEnumSource(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $fieldName = $op->string('field');
        $source = $op->string('sourceEntity');

        $field = $this->requireField($op, $sim, $entity, $fieldName);
        $sourceExists = $this->requireEntity($op, $sim, $source, 'sourceEntity');
        if ($field === null || !$sourceExists) {
            return;
        }

        if (($field['type'] ?? null) !== 'enum') {
            $this->fail($op, 'V11', sprintf('"%s.%s" no es un campo "enum".', $entity, $fieldName));

            return;
        }
        if (($field['enumValues'] ?? []) !== []) {
            $this->fail($op, 'V11', sprintf('"%s.%s" ya tiene valores propios; un campo no puede tener valores propios y entidad fuente a la vez.', $entity, $fieldName));

            return;
        }
        if (($field['enumSource'] ?? null) !== null) {
            $this->fail($op, 'V11', sprintf('"%s.%s" ya tiene la entidad fuente "%s".', $entity, $fieldName, $field['enumSource']));

            return;
        }

        $sim->setEnumSource($entity, $fieldName, $source);
    }

    private function setFieldRequired(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $fieldName = $op->string('field');

        if ($this->requireField($op, $sim, $entity, $fieldName) === null) {
            return;
        }

        $required = $this->bool($op, 'required', false);
        if (!$required && $op->has('requiredDefault')) {
            $this->fail($op, 'V9', '"requiredDefault" solo tiene sentido cuando "required" es true.');

            return;
        }

        $sim->setRequired($entity, $fieldName, $required);
    }

    private function setFieldActions(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $fieldName = $op->string('field');

        $field = $this->requireField($op, $sim, $entity, $fieldName);
        if ($field === null) {
            return;
        }

        if (($field['type'] ?? null) !== 'enum') {
            $this->fail($op, 'V11', sprintf('"%s.%s" no es un campo "enum".', $entity, $fieldName));

            return;
        }
        if (($field['enumSource'] ?? null) !== null) {
            $this->fail($op, 'V11', sprintf('"%s.%s" toma sus valores de la entidad "%s"; una botonera de acciones necesita su propio catálogo de acciones.', $entity, $fieldName, $field['enumSource']));

            return;
        }

        if (!$op->has('responseField')) {
            $sim->setActionsTarget($entity, $fieldName, null);

            return;
        }

        $target = $op->string('responseField');
        $destination = $this->requireField($op, $sim, $entity, $target);
        if ($destination === null) {
            return;
        }

        if ($target === $fieldName) {
            $this->fail($op, 'V11', 'El campo de respuesta no puede ser el propio campo de botones.');

            return;
        }
        if (!in_array($destination['type'] ?? null, ['string', 'text'], true)) {
            $this->fail($op, 'V11', sprintf('"%s.%s" tiene que ser un campo de texto para guardar la respuesta.', $entity, $target));

            return;
        }
        foreach ($sim->fields($entity) as $other) {
            if (($other['name'] ?? null) !== $fieldName && ($other['actionsTarget'] ?? null) === $target) {
                $this->fail($op, 'V11', sprintf('"%s.%s" ya es el campo de respuesta de "%s".', $entity, $target, $other['name']));

                return;
            }
        }

        $sim->setActionsTarget($entity, $fieldName, $target);
    }

    private function setFieldReadOnly(PlanOperation $op, SimulatedSchema $sim): void
    {
        if ($this->requireField($op, $sim, $op->string('entity'), $op->string('field')) === null) {
            return;
        }

        $sim->setReadOnly($op->string('entity'), $op->string('field'), $this->bool($op, 'readOnly', false));
    }

    private function setFieldDefaultExpression(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $fieldName = $op->string('field');
        $expression = trim($op->string('expression'));

        if ($this->requireField($op, $sim, $entity, $fieldName) === null) {
            return;
        }

        if ($expression === '' || mb_strlen($expression) > 500) {
            $this->fail($op, 'V13', '"expression" no puede estar vacía ni superar 500 caracteres.');

            return;
        }

        // lookup('Entidad', ...) tiene que apuntar a una entidad que exista en
        // este punto del plan; si no, el valor por defecto quedaría vacío sin
        // avisar nunca.
        $ok = true;
        if (preg_match_all('/lookup\(\s*[\'"]([^\'"]+)[\'"]/', $expression, $matches) > 0) {
            foreach (array_unique($matches[1]) as $target) {
                $ok = $this->requireEntity($op, $sim, $target, 'expression') && $ok;
            }
        }

        if ($ok) {
            try {
                $this->expressions->validateExpression($expression, $this->syntheticMeta($sim, $entity));
            } catch (FormulaException $e) {
                $this->fail($op, 'V13', $e->getMessage());
            }
        }
    }

    // ----------------------------------------------------------------- relaciones

    private function createRelation(PlanOperation $op, SimulatedSchema $sim, bool $oneToOne): void
    {
        $many = $op->string('manyEntity');
        $one = $op->string('oneEntity');
        $belongsTo = $op->string('belongsToName');
        $hasMany = $op->string('hasManyName');
        $fk = $op->string('fkColumn');

        $ok = $this->requireCustomizable($op, $sim, $many, 'manyEntity');
        $ok = $this->requireEntity($op, $sim, $one, 'oneEntity') && $ok;
        $ok = $this->format($op, 'belongsToName', $belongsTo, self::RE_LOGICAL, 'minúscula inicial en camelCase, p. ej. "cliente"') && $ok;
        $ok = $this->format($op, 'hasManyName', $hasMany, self::RE_LOGICAL, 'minúscula inicial en camelCase, p. ej. "cotizaciones"') && $ok;
        $ok = $this->format($op, 'fkColumn', $fk, self::RE_PHYSICAL, 'minúsculas, dígitos y "_", p. ej. "cliente_id"') && $ok;

        if ($ok && $many === $one && ($belongsTo === $hasMany || $hasMany === $belongsTo . 'Id')) {
            $ok = $this->fail($op, 'V12', 'En una relación de una entidad consigo misma, "belongsToName" y "hasManyName" deben ser distintos (y "hasManyName" no puede ser "belongsToNameId").');
        }

        if ($ok) {
            // La FK entra como un campo "{belongsToName}Id" en el lado "muchos".
            $ok = $this->checkNewMember($op, $sim, $many, $belongsTo, $fk, 'V12', true);
            $ok = $this->checkNewMember($op, $sim, $one, $hasMany, null, 'V12') && $ok;
        }

        if (!$ok) {
            return;
        }

        $sim->addField($many, $sim->newField($belongsTo . 'Id', $fk, 'id', null, true));
        $sim->addRelation($many, ['name' => $belongsTo, 'type' => 'belongsTo', 'target' => $one, 'viaTable' => null, 'managed' => true]);
        $sim->addRelation($one, ['name' => $hasMany, 'type' => $oneToOne ? 'hasOne' : 'hasMany', 'target' => $many, 'viaTable' => null, 'managed' => true]);
    }

    private function createManyToMany(PlanOperation $op, SimulatedSchema $sim): void
    {
        $a = $op->string('entityA');
        $b = $op->string('entityB');
        $nameA = $op->string('nameOnA');
        $nameB = $op->string('nameOnB');
        $via = $op->string('viaTable');

        $ok = $this->requireEntity($op, $sim, $a, 'entityA');
        $ok = $this->requireEntity($op, $sim, $b, 'entityB') && $ok;
        $ok = $this->format($op, 'nameOnA', $nameA, self::RE_LOGICAL, 'minúscula inicial en camelCase, p. ej. "etiquetas"') && $ok;
        $ok = $this->format($op, 'nameOnB', $nameB, self::RE_LOGICAL, 'minúscula inicial en camelCase, p. ej. "productos"') && $ok;
        $ok = $this->format($op, 'viaTable', $via, self::RE_PHYSICAL, 'minúsculas, dígitos y "_", p. ej. "producto_etiqueta"') && $ok;

        if ($ok && $a === $b && $nameA === $nameB) {
            $ok = $this->fail($op, 'V12', 'En una relación de una entidad consigo misma, "nameOnA" y "nameOnB" deben ser distintos.');
        }
        if ($ok) {
            $ok = $this->checkNewMember($op, $sim, $a, $nameA, null, 'V12');
            $ok = $this->checkNewMember($op, $sim, $b, $nameB, null, 'V12') && $ok;
            if ($sim->hasTable($via)) {
                $ok = $this->fail($op, 'V7', sprintf('La tabla "%s" ya está en uso por otra entidad, una relación o el sistema.', $via));
            }
        }

        if (!$ok) {
            return;
        }

        $sim->addRelation($a, ['name' => $nameA, 'type' => 'manyToMany', 'target' => $b, 'viaTable' => $via, 'managed' => true]);
        $sim->addRelation($b, ['name' => $nameB, 'type' => 'manyToMany', 'target' => $a, 'viaTable' => $via, 'managed' => true]);
    }

    // ------------------------------------------------------------------- fórmulas

    private function setEntityFormula(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $script = $op->string('script');

        if (!$this->requireEntity($op, $sim, $entity)) {
            return;
        }

        $ok = true;

        // addCurrencyField (o una fórmula existente) ya dejó líneas: este script
        // las reemplazaría enteras, así que tiene que repetirlas.
        $existing = $sim->formula($entity);
        if ($existing !== null) {
            $kept = $this->formulaTargets($script);
            $missing = [];
            foreach ($this->formulaTargets($existing) as $target) {
                if (!in_array($target, $kept, true)) {
                    $missing[] = $this->formulaLineFor($existing, $target);
                }
            }
            if ($missing !== []) {
                $ok = $this->fail($op, 'V13', sprintf(
                    'Este script reemplaza la fórmula completa de "%s" y le faltan %d línea(s) que ya estaban en ella (las agregó un campo de moneda u otra operación anterior del plan). Copia %s dentro de "script": %s',
                    $entity,
                    count($missing),
                    count($missing) === 1 ? 'esta línea' : 'estas líneas',
                    implode(' | ', $missing),
                ));
            }
        }

        foreach ($this->relatedReferences($script) as $name) {
            if (!$this->isReadableRelated($sim, $entity, $name)) {
                $ok = $this->fail($op, 'V13', sprintf('related("%s"): "%s" no es una relación belongsTo ni un campo enum con entidad fuente de "%s".', $name, $name, $entity));
            }
        }

        if ($ok) {
            try {
                $this->formulas->validate($script, $this->syntheticMeta($sim, $entity));
            } catch (FormulaException $e) {
                $ok = $this->fail($op, 'V13', $e->getMessage());
            }
        }

        if ($ok) {
            $sim->setFormula($entity, $script);
        }
    }

    /** La línea completa de $script que asigna $target, o el solo nombre si no se encuentra. */
    private function formulaLineFor(string $script, string $target): string
    {
        foreach (preg_split('/\r\n|\r|\n/', $script) ?: [] as $raw) {
            $line = trim($raw);
            if (str_contains($line, ':') && trim(explode(':', $line, 2)[0]) === $target) {
                return $line;
            }
        }

        return $target;
    }

    /** @return array<int, string> */
    private function formulaTargets(string $script): array
    {
        $targets = [];
        foreach (preg_split('/\r\n|\r|\n/', $script) ?: [] as $raw) {
            $line = trim($raw);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, ':')) {
                continue;
            }
            $targets[] = trim(explode(':', $line, 2)[0]);
        }

        return $targets;
    }

    /** @return array<int, string> */
    private function relatedReferences(string $script): array
    {
        preg_match_all('/related\(\s*([\'"])([A-Za-z0-9_]+)\1\s*\)/', $script, $matches);

        return array_values(array_unique($matches[2]));
    }

    private function isReadableRelated(SimulatedSchema $sim, string $entity, string $name): bool
    {
        $relation = $sim->relation($entity, $name);
        if ($relation !== null) {
            return in_array($relation['type'] ?? null, ['belongsTo', 'linkParent'], true);
        }

        $field = $sim->field($entity, $name);

        return $field !== null && ($field['type'] ?? null) === 'enum' && ($field['enumSource'] ?? null) !== null;
    }

    /** EntityMeta mínimo con el estado simulado, solo para que el evaluador parsee el script. */
    // ------------------------------------------------------------ plantillas de impresión

    private function definePrintTemplate(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $name = trim($op->string('name'));

        if (!$this->requireEntity($op, $sim, $entity)) {
            return;
        }

        $ok = true;
        if ($name === '' || mb_strlen($name) > PrintTemplateAdministrator::MAX_NAME_LENGTH) {
            $ok = $this->fail($op, 'V18', sprintf('"name" debe tener entre 1 y %d caracteres.', PrintTemplateAdministrator::MAX_NAME_LENGTH));
        } elseif (isset($this->printTemplates[$entity][mb_strtolower($name)])) {
            $ok = $this->fail($op, 'V18', sprintf('Ya hay otra plantilla "%s" para "%s" en este plan.', $name, $entity));
        }

        $paper = $op->args['paperSize'] ?? 'A4';
        if (!is_string($paper) || !in_array($paper, PrintTemplate::PAPER_SIZES, true)) {
            $ok = $this->fail($op, 'V18', sprintf('"paperSize" debe ser uno de %s.', implode(', ', PrintTemplate::PAPER_SIZES)));
        }
        $orientation = $op->args['orientation'] ?? 'portrait';
        if (!is_string($orientation) || !in_array($orientation, PrintTemplate::ORIENTATIONS, true)) {
            $ok = $this->fail($op, 'V18', sprintf('"orientation" debe ser uno de %s.', implode(', ', PrintTemplate::ORIENTATIONS)));
        }

        $parts = ['body' => 'Cuerpo', 'header' => 'Cabecera', 'footer' => 'Pie de página', 'fileName' => 'Nombre del archivo'];
        foreach ($parts as $arg => $label) {
            $source = $op->args[$arg] ?? null;
            if ($source === null) {
                if ($arg === 'body') {
                    $ok = $this->fail($op, 'V18', 'Cuerpo: es obligatorio.');
                }
                continue;
            }
            if (!is_string($source)) {
                $ok = $this->fail($op, 'V18', sprintf('"%s" debe ser texto.', $arg));
                continue;
            }
            if ($arg === 'body' && trim($source) === '') {
                $ok = $this->fail($op, 'V18', 'Cuerpo: es obligatorio.');
                continue;
            }
            if (mb_strlen($source) > PrintTemplateAdministrator::MAX_PART_LENGTH) {
                $ok = $this->fail($op, 'V18', sprintf('%s: máximo %d caracteres.', $label, PrintTemplateAdministrator::MAX_PART_LENGTH));
                continue;
            }
            // The same sandbox that refuses the template when it is saved.
            foreach ($this->printRenderer?->validate($source, $label) ?? [] as $issue) {
                $ok = $this->fail($op, 'V18', $issue);
            }
        }

        if ($ok) {
            $this->printTemplates[$entity][mb_strtolower($name)] = true;
        }
    }

    // ------------------------------------------------------------ informes y tableros

    private function defineReport(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $name = trim($op->string('name'));

        if (!$this->requireEntity($op, $sim, $entity)) {
            return;
        }

        $ok = true;
        if ($name === '' || mb_strlen($name) > ReportAdministrator::MAX_NAME_LENGTH) {
            $ok = $this->fail($op, 'V19', sprintf('"name" debe tener entre 1 y %d caracteres.', ReportAdministrator::MAX_NAME_LENGTH));
        } elseif ($this->reportEntity($name) !== null) {
            $ok = $this->fail($op, 'V19', sprintf('Ya hay un informe "%s".', $name));
        }

        foreach (['groupGranularity', 'seriesGranularity'] as $arg) {
            $value = $op->args[$arg] ?? null;
            if ($value !== null && (!is_string($value) || DateGranularity::tryFrom($value) === null)) {
                $ok = $this->fail($op, 'V19', sprintf('"%s" debe ser uno de day, week, month, year.', $arg));
            }
        }

        try {
            $definition = ReportDefinition::fromArray($op->args);
        } catch (\InvalidArgumentException $e) {
            $this->fail($op, 'V19', $e->getMessage());

            return;
        }

        if ($this->reportAdmin !== null) {
            foreach ($this->reportAdmin->definitionIssuesFor($this->reportMeta($sim, $entity), $definition) as $issue) {
                $ok = $this->fail($op, 'V19', $issue);
            }
        }

        if ($ok) {
            $this->reports[mb_strtolower($name)] = $entity;
        }
    }

    /** The entity as a report sees it: its fields plus the dates every record carries. */
    private function reportMeta(SimulatedSchema $sim, string $entity): EntityMeta
    {
        $meta = $this->syntheticMeta($sim, $entity);
        $fields = $meta->fields;
        foreach (['createdAt' => 'created_at', 'modifiedAt' => 'modified_at'] as $name => $column) {
            if ($meta->fieldByLogicalName($name) === null) {
                $fields[] = new FieldDefinition($name, $column, FieldType::DateTime, FieldVisibility::System, nullable: false);
            }
        }

        return new EntityMeta($meta->name, $meta->table, $meta->supportsOwnScope, $meta->supportsTeamScope, $fields, $meta->relations, $meta->layout, $meta->formula);
    }

    /** The entity of a report already defined by the plan or saved before, by name; null when there is none. */
    private function reportEntity(string $name): ?string
    {
        $key = mb_strtolower(trim($name));
        if (isset($this->reports[$key])) {
            return $this->reports[$key];
        }

        foreach ($this->reportAdmin?->all() ?? [] as $report) {
            if (mb_strtolower($report->name) === $key) {
                return $report->entityName;
            }
        }

        return null;
    }

    private function defineDashboard(PlanOperation $op): void
    {
        $name = trim($op->string('name'));
        $ok = true;

        if ($name === '' || mb_strlen($name) > DashboardAdministrator::MAX_NAME_LENGTH) {
            $ok = $this->fail($op, 'V19', sprintf('"name" debe tener entre 1 y %d caracteres.', DashboardAdministrator::MAX_NAME_LENGTH));
        } elseif (isset($this->dashboards[mb_strtolower($name)])) {
            $ok = $this->fail($op, 'V19', sprintf('Ya hay otro tablero "%s" en este plan.', $name));
        }

        $roles = $op->args['roles'] ?? [];
        if (!is_array($roles) || array_filter($roles, static fn (mixed $r): bool => !is_string($r) || trim($r) === '') !== []) {
            $ok = $this->fail($op, 'V19', '"roles" debe ser una lista de nombres de rol.');
        }

        $panels = $op->args['panels'] ?? [];
        if (!is_array($panels) || $panels === []) {
            $this->fail($op, 'V19', '"panels" necesita al menos un panel.');

            return;
        }

        foreach (array_values($panels) as $i => $panel) {
            $label = sprintf('Panel %d', $i + 1);
            if (!is_array($panel)) {
                $ok = $this->fail($op, 'V19', sprintf('%s: debe ser un objeto con "report" y "width".', $label));
                continue;
            }
            $report = $panel['report'] ?? null;
            if (!is_string($report) || $this->reportEntity($report) === null) {
                $ok = $this->fail($op, 'V19', sprintf('%s: el informe "%s" no existe en este punto del plan; defínelo antes con defineReport.', $label, is_string($report) ? $report : get_debug_type($report)));
            }
            foreach (['width' => [DashboardPanel::MIN_WIDTH, DashboardPanel::MAX_WIDTH, true], 'height' => [DashboardPanel::MIN_HEIGHT, DashboardPanel::MAX_HEIGHT, false]] as $key => [$min, $max, $required]) {
                $value = $panel[$key] ?? null;
                if ($value === null && !$required) {
                    continue;
                }
                if (!is_int($value) || $value < $min || $value > $max) {
                    $ok = $this->fail($op, 'V19', sprintf('%s: "%s" debe ser un entero entre %d y %d.', $label, $key, $min, $max));
                }
            }
            if (isset($panel['drillDown']) && !is_bool($panel['drillDown'])) {
                $ok = $this->fail($op, 'V19', sprintf('%s: "drillDown" debe ser verdadero o falso.', $label));
            }
        }

        if ($ok) {
            $this->dashboards[mb_strtolower($name)] = true;
        }
    }

    private function placeReport(PlanOperation $op, SimulatedSchema $sim): void
    {
        $report = $op->string('report');
        $entity = $op->string('entity');
        $destination = $op->string('destination');

        $reportEntity = $this->reportEntity($report);
        if ($reportEntity === null) {
            $this->fail($op, 'V19', sprintf('El informe "%s" no existe en este punto del plan; defínelo antes con defineReport.', $report));

            return;
        }
        if (!$this->requireEntity($op, $sim, $entity)) {
            return;
        }
        if (!in_array($destination, ReportPlacement::DESTINATIONS, true)) {
            $this->fail($op, 'V19', sprintf('"destination" debe ser uno de %s.', implode(', ', ReportPlacement::DESTINATIONS)));

            return;
        }

        if (in_array($destination, ReportPlacement::DETAIL_DESTINATIONS, true)) {
            $links = array_filter($sim->relations($reportEntity), static fn (array $r): bool => ($r['type'] ?? null) === 'belongsTo' && ($r['target'] ?? null) === $entity);
            if (count($links) !== 1) {
                $this->fail($op, 'V19', sprintf('El informe "%s" debe tener una única relación hacia "%s" para mostrarse dentro de un registro suyo.', $report, $entity));
            }
        }
    }

    // ------------------------------------------------------------ reglas automáticas

    private function addAutomationRule(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        $event = $op->string('event');
        $mode = $op->args['executionMode'] ?? 'atomic';

        if (!$this->requireEntity($op, $sim, $entity)) {
            return;
        }

        if (!is_string($mode) || AutomationMode::tryFrom($mode) === null) {
            $this->fail($op, 'V17', sprintf('"executionMode" ("%s") no es un modo válido (atomic, eventual).', is_string($mode) ? $mode : get_debug_type($mode)));

            return;
        }

        if (trim($op->string('name')) === '') {
            $this->fail($op, 'V17', '"name" no puede estar vacío.');

            return;
        }

        if ($event === 'scheduled') {
            $schedule = $op->args['schedule'] ?? null;
            if (!is_string($schedule) || trim($schedule) === '' || ($this->schedules !== null && !$this->schedules->isValid($schedule))) {
                $this->fail($op, 'V17', 'Una regla programada necesita "schedule": cinco campos de cron, por ejemplo "0 8 * * 1-5".');

                return;
            }
            $policy = $op->args['repeatPolicy'] ?? 'once';
            if (!is_string($policy) || !in_array($policy, \Xplaya\Core\Access\Automation\AutomationRule::REPEAT_POLICIES, true)) {
                $this->fail($op, 'V17', '"repeatPolicy" debe ser once, daily o each_run.');

                return;
            }
            if ($mode !== 'eventual') {
                $this->fail($op, 'V17', 'Una regla programada corre sola, sin un guardado que la espere: "executionMode" debe ser "eventual".');

                return;
            }
        }

        // Shape first, then the schema as the plan would have left it.
        try {
            [$conditions, $actions] = $this->ruleParser->parseDefinition($op->args['conditions'] ?? null, $op->args['actions'] ?? null);

            $metas = new class ($this, $sim) implements EntityMetaProviderInterface {
                public function __construct(private readonly SetupPlanValidator $validator, private readonly SimulatedSchema $sim)
                {
                }

                public function get(string $entityType): EntityMeta
                {
                    return $this->validator->metaOf($this->sim, $entityType);
                }

                public function has(string $entityType): bool
                {
                    return $this->sim->has($entityType);
                }

                public function all(): array
                {
                    return [];
                }

                public function invalidate(): void
                {
                }
            };

            (new AutomationRuleValidator($metas, $this->expressions, $this->connectors))->validate($entity, $event, AutomationMode::from($mode), $conditions, $actions);
        } catch (InvalidAutomationRuleException $e) {
            foreach ($e->issues as $issue) {
                $this->fail($op, 'V17', $issue);
            }

            return;
        }

        $this->requireButtonPresentation($op, $sim, $entity, $actions);
    }

    /**
     * A rule that offers buttons must also say how they look: the label and
     * the color of every button it offers, and a title above them. Without
     * them the buttons show their English code, all in gray, with no hint of
     * what is being answered.
     *
     * @param array<int, RuleAction> $actions
     */
    private function requireButtonPresentation(PlanOperation $op, SimulatedSchema $sim, string $entity, array $actions): void
    {
        $offered = [];
        $written = [];
        $noAudience = [];
        $this->collectButtonWrites($sim, $entity, $actions, $offered, $written, $noAudience);

        foreach ($noAudience as $field => $unused) {
            $this->fail($op, 'V17', sprintf('La regla ofrece los botones de "%s" pero no dice quién puede responderlos: agrega "answerBy" a esa acción, por ejemplo {"roles": ["role-id"]}, {"users": ["user-id"]}, {"usersFormula": "assignedUserId"} o {"all": true}. Pregunta o decide la audiencia; no la dejes por omisión.', $field));
        }

        foreach ($offered as $field => $codes) {
            foreach ($codes as $code) {
                foreach (['label', 'color'] as $column) {
                    if (!isset($written[$field . '.' . $code . '.' . $column])) {
                        $this->fail($op, 'V17', sprintf('La regla ofrece el botón "%s" de "%s" pero no escribe su %s: agrega una asignación "%s.%s.%s".', $code, $field, $column === 'label' ? 'etiqueta (label)' : 'color', $field, $code, $column));
                    }
                }
            }
            $hasTitle = false;
            foreach (array_keys($written) as $path) {
                if (str_starts_with($path, $field . '.') && str_ends_with($path, '.title')) {
                    $hasTitle = true;
                }
            }
            if (!$hasTitle) {
                $this->fail($op, 'V17', sprintf('La regla ofrece los botones de "%s" pero no escribe su título: agrega una asignación "%s.%s.title" con el texto que se muestra sobre los botones.', $field, $field, $codes[0] ?? 'accept'));
            }
        }
    }

    /**
     * @param array<int, RuleAction> $actions
     * @param array<string, array<int, string>> $offered field => button codes
     * @param array<string, true> $written "field.code.column" => true
     * @param array<string, true> $noAudience fields offered by an action that names no audience
     */
    private function collectButtonWrites(SimulatedSchema $sim, string $entity, array $actions, array &$offered, array &$written, array &$noAudience = []): void
    {
        foreach ($actions as $action) {
            $target = $action->relation === null ? ($action->entity ?? $entity) : null;
            foreach ($action->assignments as $assignment) {
                $parts = explode('.', $assignment->field);
                if (count($parts) === 3) {
                    $written[$assignment->field] = true;
                    continue;
                }
                $field = $target !== null && $sim->has($target) ? ($sim->fields($target)[$assignment->field] ?? null) : null;
                if ($field === null || ($field['matrixActions'] ?? false) !== true || $assignment->isFormula) {
                    continue;
                }
                $list = is_string($assignment->value) ? json_decode($assignment->value, true) : $assignment->value;
                if (is_array($list) && $list !== []) {
                    $offered[$assignment->field] = array_values(array_filter($list, 'is_string'));
                    if ($action->answerBy === null) {
                        $noAudience[$assignment->field] = true;
                    }
                }
            }
            $this->collectButtonWrites($sim, $entity, $action->actions, $offered, $written, $noAudience);
        }
    }

    /** The entity as the plan would leave it; public only so the validator of rules can ask for it. */
    public function metaOf(SimulatedSchema $sim, string $entity): EntityMeta
    {
        return $this->syntheticMeta($sim, $entity);
    }

    private function syntheticMeta(SimulatedSchema $sim, string $entity): EntityMeta
    {
        $fields = [];
        foreach ($sim->fields($entity) as $field) {
            $type = FieldType::tryFrom((string) ($field['type'] ?? '')) ?? FieldType::String;
            $options = [];
            foreach ($field['enumValues'] ?? [] as $v) {
                $options[] = new FieldEnumOption((string) $v['value'], (string) $v['label']);
            }
            $format = ($field['format'] ?? null) !== null ? FieldFormat::tryFrom((string) $field['format']) : null;
            $fields[] = new FieldDefinition(
                logicalName: (string) $field['name'],
                column: (string) $field['column'],
                type: $type,
                visibility: FieldVisibility::Standard,
                nullable: (bool) ($field['nullable'] ?? true),
                format: $format,
                enumOptions: $options,
                enumSourceEntity: $field['enumSource'] ?? null,
                readOnly: (bool) ($field['readOnly'] ?? false),
                actionsTarget: $field['actionsTarget'] ?? null,
                matrixColumns: MatrixColumn::fromStored($field['matrixColumns'] ?? []),
                matrixActions: (bool) ($field['matrixActions'] ?? false),
            );
        }

        $relations = [];
        foreach ($sim->relations($entity) as $relation) {
            $type = RelationType::tryFrom((string) ($relation['type'] ?? ''));
            if ($type === null) {
                continue;
            }
            $relations[] = new RelationDefinition((string) $relation['name'], $type, (string) $relation['target'], $relation['viaTable'] ?? null);
        }

        return new EntityMeta(
            $entity,
            $sim->table($entity),
            $sim->ownScope($entity),
            $sim->teamScope($entity),
            $fields,
            $relations,
            new Layout([], []),
            $sim->formula($entity),
        );
    }

    // -------------------------------------------------------------------- vistas

    private function addEntityToModule(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');

        if ($this->module === null) {
            $this->fail($op, 'V16', 'Esta operación necesita que el plan declare "modulo" (con su "nombre"); agrégalo o quita la operación.');

            return;
        }

        if (!$this->requireEntity($op, $sim, $entity)) {
            return;
        }

        if (isset($this->placedInModule[$entity])) {
            $this->fail($op, 'V16', sprintf('"%s" ya se agregó al módulo en la operación "%s".', $entity, $this->placedInModule[$entity]));

            return;
        }

        $this->placedInModule[$entity] = $op->id;
    }

    /**
     * Dependencias entre campos: cada regla dice que el campo afectado solo
     * se muestra, es obligatorio o queda de solo lectura (también unos
     * registros relacionados), cuando el campo de referencia cumple
     * la condición. Lo que se puede comparar sale del campo de referencia en
     * este punto del plan (sus valores de lista, Sí/No, o solo vacío / con valor).
     */
    private function fieldDependencies(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        if (!$this->requireEntity($op, $sim, $entity)) {
            return;
        }

        $edges = [];
        foreach (array_values(is_array($op->args['rules'] ?? null) ? $op->args['rules'] : []) as $index => $rule) {
            $n = $index + 1;
            if (!is_array($rule)) {
                $this->fail($op, 'V14', sprintf('La regla %d debe ser un objeto con "field", "effect", "whenField" y "operator".', $n));
                continue;
            }

            $targetName = is_string($rule['field'] ?? null) ? $rule['field'] : '';
            $controllerName = is_string($rule['whenField'] ?? null) ? $rule['whenField'] : '';

            // El destino también puede ser una relación declarada (registros
            // relacionados), solo con el efecto "readonly". Si el nombre es
            // también el de un campo, manda el campo.
            $targetIsRelation = $targetName !== '' && $sim->field($entity, $targetName) === null && $this->isLockableRelation($sim->relation($entity, $targetName));

            foreach (['field' => $targetName, 'whenField' => $controllerName] as $key => $name) {
                $known = $sim->field($entity, $name) !== null || ($key === 'field' && $targetIsRelation) || ($key === 'whenField' && $name === '@record');
                if (($name === '' || !$known) && !isset($this->poisonedMembers[$entity . '.' . $name])) {
                    $this->fail($op, 'V14', sprintf('Regla %d: "%s" ("%s") no es un campo de "%s" en este punto del plan.', $n, $key, $name, $entity));
                }
            }

            $target = $targetIsRelation ? [] : $sim->field($entity, $targetName);

            // "@record": la condición es el estado del registro (recién creado o ya guardado), no un campo.
            if ($controllerName === '@record') {
                $values = array_values(is_array($rule['values'] ?? null) ? $rule['values'] : []);
                if (($rule['operator'] ?? null) !== 'equals' || count($values) !== 1 || !in_array($values[0], ['new', 'saved'], true)) {
                    $this->fail($op, 'V14', sprintf('Regla %d: con "@record" el operador es "equals" y el valor "new" (recién creado) o "saved" (ya guardado).', $n));
                }
                if ($target !== null && ($target['readOnly'] ?? false) === true && !in_array($rule['effect'] ?? null, ['visible', 'hidden'], true)) {
                    $this->fail($op, 'V14', sprintf('Regla %d: "%s" es de solo lectura (fijo o calculado por la fórmula): solo admite los efectos "visible" y "hidden".', $n, $targetName));
                }
                if (!in_array($rule['effect'] ?? null, ['visible', 'hidden', 'required', 'readonly'], true)) {
                    $this->fail($op, 'V14', sprintf('Regla %d: "effect" debe ser "visible", "hidden", "required" o "readonly".', $n));
                }

                continue;
            }

            $controller = $sim->field($entity, $controllerName);
            if ($target === null || $controller === null) {
                continue;
            }

            if ($targetIsRelation && ($rule['effect'] ?? null) !== 'readonly') {
                $this->fail($op, 'V14', sprintf('Regla %d: los registros relacionados "%s" solo admiten el efecto "readonly".', $n, $targetName));
            }

            if ($targetName === $controllerName) {
                $this->fail($op, 'V14', sprintf('Regla %d: un campo no puede depender de sí mismo ("%s").', $n, $targetName));
                continue;
            }
            if (($target['readOnly'] ?? false) === true && !in_array($rule['effect'] ?? null, ['visible', 'hidden'], true)) {
                $this->fail($op, 'V14', sprintf('Regla %d: "%s" es de solo lectura (fijo o calculado por la fórmula): solo admite los efectos "visible" y "hidden".', $n, $targetName));
            }

            $effect = $rule['effect'] ?? null;
            if (!in_array($effect, ['visible', 'hidden', 'required', 'readonly'], true)) {
                $this->fail($op, 'V14', sprintf('Regla %d: "effect" debe ser "visible", "hidden", "required" o "readonly".', $n));
            }

            $edges[$targetName][$controllerName] = true;
            $this->dependencyCondition($op, $n, $controller, $controllerName, $rule);
        }

        $state = [];
        $visit = function (string $field) use (&$visit, &$state, $edges, $op): void {
            if (($state[$field] ?? 0) === 2) {
                return;
            }
            if (($state[$field] ?? 0) === 1) {
                $this->fail($op, 'V14', sprintf('Las dependencias forman un ciclo que pasa por "%s".', $field));

                return;
            }
            $state[$field] = 1;
            foreach (array_keys($edges[$field] ?? []) as $next) {
                $visit($next);
            }
            $state[$field] = 2;
        };
        foreach (array_keys($edges) as $field) {
            $visit($field);
        }
    }

    /**
     * Una relación que una dependencia puede dejar de solo lectura: la
     * declaró un administrador (o este plan) y se muestra como panel o campo
     * del registro. Las hardcodeadas ya tienen su propia pantalla.
     *
     * @param array<string, mixed>|null $relation
     */
    private function isLockableRelation(?array $relation): bool
    {
        if ($relation === null || ($relation['managed'] ?? false) !== true) {
            return false;
        }

        return match ($relation['type'] ?? '') {
            'hasMany' => ($relation['viaTable'] ?? null) === null,
            'manyToMany' => ($relation['viaTable'] ?? null) !== null,
            'hasOne' => true,
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $controller
     * @param array<string, mixed> $rule
     */
    private function dependencyCondition(PlanOperation $op, int $n, array $controller, string $name, array $rule): void
    {
        $operator = is_string($rule['operator'] ?? null) ? $rule['operator'] : '';
        $values = is_array($rule['values'] ?? null) ? array_values($rule['values']) : [];
        $type = $controller['type'] ?? '';
        $catalog = is_array($controller['enumValues'] ?? null) ? array_column($controller['enumValues'], 'value') : [];

        if ($type === 'bool') {
            $allowed = ['equals'];
        } elseif ($type === 'enum' && $catalog !== []) {
            $allowed = ['equals', 'in', 'notIn', 'empty', 'notEmpty'];
        } elseif ($type === 'enum' && ($controller['enumSource'] ?? null) !== null) {
            // Los valores serían ids de registros, que un plan no conoce.
            $allowed = ['empty', 'notEmpty'];
        } else {
            $allowed = ['empty', 'notEmpty'];
        }

        if (!in_array($operator, $allowed, true)) {
            $this->fail($op, 'V14', sprintf('Regla %d: el operador "%s" no sirve para "%s". Permitidos: %s.', $n, $operator, $name, implode(', ', $allowed)));

            return;
        }

        if ($operator === 'empty' || $operator === 'notEmpty') {
            if ($values !== []) {
                $this->fail($op, 'V14', sprintf('Regla %d: "%s" no lleva valores.', $n, $operator));
            }

            return;
        }

        if ($values === [] || ($operator === 'equals' && count($values) !== 1)) {
            $this->fail($op, 'V14', sprintf('Regla %d: "%s" necesita %s.', $n, $operator, $operator === 'equals' ? 'exactamente un valor' : 'al menos un valor'));

            return;
        }

        if ($type === 'bool') {
            foreach ($values as $value) {
                if (!in_array($value, ['1', '0', 1, 0, true, false], true)) {
                    $this->fail($op, 'V14', sprintf('Regla %d: "%s" solo se compara con Sí ("1") o No ("0").', $n, $name));
                }
            }

            return;
        }

        foreach ($values as $value) {
            if (!is_string($value) || !in_array($value, $catalog, true)) {
                $this->fail($op, 'V14', sprintf('Regla %d: "%s" no es un valor de "%s". Valores: %s.', $n, is_string($value) ? $value : gettype($value), $name, implode(', ', $catalog)));
            }
        }
    }

    private function listColumns(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        if (!$this->requireEntity($op, $sim, $entity)) {
            return;
        }

        $columns = is_array($op->args['columns'] ?? null) ? $op->args['columns'] : [];
        $seen = [];
        foreach ($columns as $column) {
            if (is_string($column) && $sim->field($entity, $column) === null && isset($this->poisonedMembers[$entity . '.' . $column])) {
                continue; // lo reportó la operación que no pudo crear ese campo
            }
            if (!is_string($column) || $sim->field($entity, $column) === null) {
                $this->fail($op, 'V14', sprintf('"%s" no es un campo de "%s" (en este punto del plan).', is_string($column) ? $column : gettype($column), $entity));
                continue;
            }
            if (isset($seen[$column])) {
                $this->fail($op, 'V14', sprintf('El campo "%s" aparece más de una vez en "columns".', $column));
            }
            $seen[$column] = true;
        }

        $widths = is_array($op->args['widths'] ?? null) ? $op->args['widths'] : [];
        foreach ($widths as $name => $width) {
            if (!isset($seen[(string) $name])) {
                $this->fail($op, 'V14', sprintf('"widths" nombra "%s", que no está en "columns".', (string) $name));
            }
            if ($width !== null && $width !== '' && (!is_string($width) || preg_match(self::RE_WIDTH, $width) !== 1)) {
                $this->fail($op, 'V14', sprintf('El ancho de "%s" debe verse como "120px" o "20%%".', (string) $name));
            }
        }
    }

    private function detailLayout(PlanOperation $op, SimulatedSchema $sim): void
    {
        $entity = $op->string('entity');
        if (!$this->requireEntity($op, $sim, $entity)) {
            return;
        }

        $rows = is_array($op->args['rows'] ?? null) ? $op->args['rows'] : [];
        $seen = [];

        foreach (array_values($rows) as $index => $row) {
            $cells = is_array($row) ? ($row['cells'] ?? null) : null;
            if (!is_array($cells) || $cells === []) {
                $this->fail($op, 'V14', sprintf('La fila %d necesita al menos una celda ("cells").', $index + 1));
                continue;
            }

            $sum = 0;
            foreach ($cells as $cell) {
                if (!is_array($cell) || !isset($cell['type'], $cell['width'])) {
                    $this->fail($op, 'V14', sprintf('Cada celda de la fila %d necesita "type" y "width".', $index + 1));
                    continue;
                }
                $width = $cell['width'];
                if (!is_int($width) || $width < 1 || $width > 12) {
                    $this->fail($op, 'V14', sprintf('El ancho de una celda de la fila %d debe ser un entero entre 1 y 12.', $index + 1));
                    continue;
                }
                $sum += $width;

                if (in_array($cell['type'], ['separator', 'spacer'], true)) {
                    continue;
                }
                if ($cell['type'] !== 'field') {
                    $this->fail($op, 'V14', sprintf('Tipo de celda desconocido "%s" (usa "field", "separator" o "spacer").', is_string($cell['type']) ? $cell['type'] : gettype($cell['type'])));
                    continue;
                }

                $name = $cell['name'] ?? null;
                if (is_string($name) && $sim->field($entity, $name) === null && isset($this->poisonedMembers[$entity . '.' . $name])) {
                    continue; // lo reportó la operación que no pudo crear ese campo
                }
                if (!is_string($name) || $sim->field($entity, $name) === null) {
                    $this->fail($op, 'V14', sprintf('"%s" no es un campo de "%s" (en este punto del plan).', is_string($name) ? $name : gettype($name), $entity));
                    continue;
                }
                if (isset($seen[$name])) {
                    $this->fail($op, 'V14', sprintf('El campo "%s" aparece más de una vez en el layout.', $name));
                }
                $seen[$name] = true;
            }

            if ($sum > 12) {
                $this->fail($op, 'V14', sprintf('La fila %d suma %d columnas y el máximo es 12.', $index + 1, $sum));
            }
        }
    }

    // ------------------------------------------------------------------- helpers

    private function plan(string $code, string $message): void
    {
        $this->issues[] = new PlanIssue(null, $code, $message);
    }

    /** Registra un error y devuelve false, para encadenar con `$ok = ... && $ok`. */
    private function fail(PlanOperation $op, string $code, string $message): bool
    {
        $this->issues[] = new PlanIssue($op->id, $code, $message);

        return false;
    }

    private function bool(PlanOperation $op, string $key, bool $default): bool
    {
        $value = $op->args[$key] ?? null;

        return is_bool($value) ? $value : $default;
    }

    private function format(PlanOperation $op, string $key, string $value, string $regex, string $hint): bool
    {
        if (preg_match($regex, $value) === 1) {
            return true;
        }

        return $this->fail($op, 'V5', sprintf('"%s" ("%s") no tiene un formato válido: %s.', $key, $value, $hint));
    }

    private function snake(string $camel): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $camel));
    }

    /**
     * La entidad tiene que existir en este punto del plan. Si no existe pero un
     * createEntity posterior la crea, el mensaje lo dice: es el error de orden
     * más común de un plan generado.
     */
    private function requireEntity(PlanOperation $op, SimulatedSchema $sim, string $entity, string $arg = 'entity'): bool
    {
        if ($sim->has($entity)) {
            return true;
        }
        if (isset($this->poisonedEntities[$entity])) {
            return false;
        }

        $later = $sim->plannedBy($entity);
        $hint = $later !== null ? sprintf(' La crea la operación "%s", que va más adelante: muévela antes.', $later) : '';

        return $this->fail($op, 'V6', sprintf('"%s" ("%s") no existe en este punto del plan.%s', $arg, $entity, $hint));
    }

    private function requireCustomizable(PlanOperation $op, SimulatedSchema $sim, string $entity, string $arg = 'entity'): bool
    {
        if (!$this->requireEntity($op, $sim, $entity, $arg)) {
            return false;
        }
        if ($sim->isCustomizable($entity)) {
            return true;
        }

        $later = $this->laterEnables[$entity] ?? null;
        $hint = $later !== null
            ? sprintf(' La habilita la operación "%s", que va más adelante: muévela antes.', $later)
            : ' Agrega antes una operación enableCustomization.';

        return $this->fail($op, 'V6', sprintf('"%s" no permite agregarle campos todavía.%s', $entity, $hint));
    }

    /**
     * @return array<string, mixed>|null el campo simulado, o null si ya se reportó el motivo
     */
    private function requireField(PlanOperation $op, SimulatedSchema $sim, string $entity, string $fieldName): ?array
    {
        if (!$this->requireEntity($op, $sim, $entity)) {
            return null;
        }

        $field = $sim->field($entity, $fieldName);
        if ($field !== null) {
            return $field;
        }
        if (isset($this->poisonedMembers[$entity . '.' . $fieldName])) {
            return null;
        }

        $this->fail($op, 'V8', sprintf('"%s" no es un campo de "%s" en este punto del plan.', $fieldName, $entity));

        return null;
    }

    /**
     * Colisiones de un campo o relación nuevo: nombre, columna, nombres
     * reservados, y el par relación "x" / campo "xId".
     */
    private function checkNewMember(PlanOperation $op, SimulatedSchema $sim, string $entity, string $name, ?string $column, string $code = 'V7', bool $withFkField = false): bool
    {
        if (!$sim->has($entity)) {
            return true;
        }

        $ok = true;
        $names = $withFkField ? [$name, $name . 'Id'] : [$name];

        foreach ($names as $candidate) {
            if (in_array($candidate, self::RESERVED_NAMES, true)) {
                $ok = $this->fail($op, $code, sprintf('"%s" es un nombre reservado del sistema.', $candidate));
            } elseif ($sim->hasMember($entity, $candidate)) {
                $ok = $this->fail($op, $code, sprintf('"%s" ya existe en "%s" como campo o relación.', $candidate, $entity));
            } elseif (str_ends_with($candidate, 'Id') && $sim->relation($entity, substr($candidate, 0, -2)) !== null) {
                $ok = $this->fail($op, $code, sprintf('"%s" choca con el campo que ya crea la relación "%s".', $candidate, substr($candidate, 0, -2)));
            }
        }

        // Un campo/relación "x" también choca si ya existe el campo "xId" de una relación.
        if (!$withFkField && $sim->relation($entity, $name) === null) {
            $fk = $sim->field($entity, $name . 'Id');
            if ($fk !== null && ($fk['type'] ?? null) === 'id') {
                $ok = $this->fail($op, $code, sprintf('"%s" choca con la relación que ya usa el campo "%sId".', $name, $name));
            }
        }

        if ($column !== null) {
            if (in_array($column, self::RESERVED_COLUMNS, true)) {
                $ok = $this->fail($op, $code, sprintf('La columna "%s" está reservada por el sistema.', $column));
            } elseif ($sim->hasColumn($entity, $column)) {
                $ok = $this->fail($op, $code, sprintf('La columna "%s" ya existe en "%s".', $column, $entity));
            }
        }

        return $ok;
    }

    /** Anota qué quedó sin crearse porque la operación falló (para silenciar cascadas). */
    private function markFailed(PlanOperation $op): void
    {
        $a = $op->args;
        $str = static fn (string $key): ?string => isset($a[$key]) && is_string($a[$key]) ? $a[$key] : null;

        switch ($op->op) {
            case 'createEntity':
                if ($str('name') !== null) {
                    $this->poisonedEntities[$str('name')] ??= $op->id;
                }
                break;
            case 'addField':
                $this->poisonMember($op, $str('entity'), $str('name'));
                break;
            case 'addCurrencyField':
                $base = $str('baseName');
                if ($base !== null) {
                    $this->poisonMember($op, $str('entity'), $base);
                    $this->poisonMember($op, $str('entity'), $base . 'MonedaId');
                    $this->poisonMember($op, $str('entity'), $base . 'Convertido');
                }
                break;
            case 'createRelation':
            case 'createOneToOneRelation':
                $this->poisonMember($op, $str('manyEntity'), $str('belongsToName'));
                $this->poisonMember($op, $str('oneEntity'), $str('hasManyName'));
                break;
            case 'createManyToManyRelation':
                $this->poisonMember($op, $str('entityA'), $str('nameOnA'));
                $this->poisonMember($op, $str('entityB'), $str('nameOnB'));
                break;
            default:
                break;
        }
    }

    private function poisonMember(PlanOperation $op, ?string $entity, ?string $member): void
    {
        if ($entity !== null && $member !== null) {
            $this->poisonedMembers[$entity . '.' . $member] ??= $op->id;
        }
    }
}
