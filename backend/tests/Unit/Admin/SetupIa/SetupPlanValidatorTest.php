<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin\SetupIa;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\FormulaEvaluatorInterface;
use Xplaya\Core\Access\Exception\FormulaException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Admin\SetupIa\PlanIssue;
use Xplaya\Core\Admin\SetupIa\SchemaSnapshot;
use Xplaya\Core\Admin\SetupIa\SetupPlanParser;
use Xplaya\Core\Admin\SetupIa\SetupPlanValidator;

/**
 * V5-V15 del contrato del Setup IA: el plan se recorre sobre un esquema
 * simulado y cada operación se valida contra lo que las anteriores
 * habrían creado. PHP puro: el evaluador de fórmulas es un doble que
 * registra lo que recibe, sin ExpressionLanguage ni base.
 */
final class SetupPlanValidatorTest extends TestCase
{
    /** @var array<int, array{script: string, meta: EntityMeta}> */
    private array $validated = [];

    private FormulaEvaluatorInterface $formulas;

    protected function setUp(): void
    {
        $this->validated = [];
        $test = $this;
        $this->formulas = new class($test) implements FormulaEvaluatorInterface {
            public function __construct(private readonly SetupPlanValidatorTest $test)
            {
            }

            public function evaluate(string $script, EntityMeta $meta, array $record): array
            {
                return [];
            }

            public function validate(string $script, EntityMeta $meta): void
            {
                $this->test->recordValidation($script, $meta);
                if (str_contains($script, 'BOOM')) {
                    throw new FormulaException('Línea 1: boom.');
                }
            }
        };
    }

    public function recordValidation(string $script, EntityMeta $meta): void
    {
        $this->validated[] = ['script' => $script, 'meta' => $meta];
    }

    // ------------------------------------------------------------------ fixtures

    /** @param array<string, mixed> $extra */
    private static function field(string $name, string $column, string $type = 'string', bool $nullable = true, array $extra = []): array
    {
        return array_merge([
            'name' => $name, 'column' => $column, 'label' => $name, 'type' => $type, 'format' => null,
            'nullable' => $nullable, 'required' => false, 'readOnly' => false, 'enumValues' => [], 'enumSource' => null,
        ], $extra);
    }

    /** @param array<int, array<string, mixed>> $fields */
    private static function entity(string $name, string $table, bool $codeDefined, bool $customizable, array $fields): array
    {
        return [
            'name' => $name, 'label' => $name, 'table' => $table, 'codeDefined' => $codeDefined,
            'customizable' => $customizable, 'ownScope' => true, 'teamScope' => true, 'formula' => null,
            'fields' => $fields, 'relations' => [],
        ];
    }

    private static function snapshot(): SchemaSnapshot
    {
        return SchemaSnapshot::fromEntities([
            self::entity('Account', 'account', false, true, [
                self::field('name', 'name'),
                self::field('detail', 'detail', 'text'),
            ]),
            self::entity('Task', 'task', true, false, [
                self::field('name', 'name'),
            ]),
            self::entity('Moneda', 'moneda', true, false, [
                self::field('name', 'name'),
                self::field('tasaConversion', 'tasa_conversion', 'decimal'),
            ]),
        ], true);
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $ops [id, op, args]
     * @return array<int, PlanIssue>
     */
    private function validatePlan(array $ops, ?SchemaSnapshot $snapshot = null, ?\Xplaya\Core\Access\Contract\ConnectorGatewayInterface $connectors = null): array
    {
        $json = json_encode([
            'version' => 1,
            'resumen' => 'plan de prueba',
            'operaciones' => array_map(
                static fn (array $o): array => ['id' => $o[0], 'op' => $o[1], 'motivo' => 'prueba', 'args' => (object) $o[2]],
                $ops,
            ),
            'supuestos' => [],
            'noSoportado' => [],
        ], JSON_THROW_ON_ERROR);

        $parsed = (new SetupPlanParser())->parse($json);
        self::assertTrue($parsed->isValid(), 'el plan de prueba debe pasar el parser: ' . json_encode(array_map(static fn (PlanIssue $i): array => $i->toArray(), $parsed->issues), JSON_UNESCAPED_UNICODE));
        self::assertNotNull($parsed->plan);

        return (new SetupPlanValidator($this->formulas, RealExpressions::make(), connectors: $connectors))->validate($parsed->plan, $snapshot ?? self::snapshot());
    }

    /**
     * @param array<int, PlanIssue> $issues
     * @return array<int, string> "idOperación:código" (o "-:código" para el plan entero)
     */
    private static function keys(array $issues): array
    {
        return array_map(static fn (PlanIssue $i): string => ($i->operationId ?? '-') . ':' . $i->code, $issues);
    }

    /** @param array<int, PlanIssue> $issues */
    private static function messages(array $issues): string
    {
        return implode(' | ', array_map(static fn (PlanIssue $i): string => $i->message, $issues));
    }

    // ---------------------------------------------------------------- plan válido

    public function testButcherShopPlanIsValid(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
            ['op2', 'addField', ['entity' => 'Producto', 'name' => 'categoria', 'column' => 'categoria', 'type' => 'enum']],
            ['op3', 'addEnumValue', ['entity' => 'Producto', 'field' => 'categoria', 'value' => 'res', 'label' => 'Res']],
            ['op4', 'addEnumValue', ['entity' => 'Producto', 'field' => 'categoria', 'value' => 'cerdo', 'label' => 'Cerdo']],
            ['op5', 'addField', ['entity' => 'Producto', 'name' => 'unidad', 'column' => 'unidad', 'type' => 'string', 'nullable' => false, 'default' => 'kg']],
            ['op6', 'addCurrencyField', ['entity' => 'Producto', 'baseName' => 'precioVenta', 'baseColumn' => 'precio_venta']],
            ['op7', 'createEntity', ['name' => 'Proveedor', 'table' => 'proveedor']],
            ['op8', 'addField', ['entity' => 'Proveedor', 'name' => 'telefono', 'column' => 'telefono', 'type' => 'phone']],
            ['op9', 'createRelation', ['manyEntity' => 'Producto', 'oneEntity' => 'Proveedor', 'belongsToName' => 'proveedor', 'hasManyName' => 'productos', 'fkColumn' => 'proveedor_id']],
            ['op10', 'setEntityFormula', ['entity' => 'Producto', 'script' => "precioVentaConvertido: related(\"precioVentaMonedaId\") ? precioVenta * related(\"precioVentaMonedaId\")['tasaConversion'] : null\ndetail: upper(name)"]],
            ['op11', 'setListColumns', ['entity' => 'Producto', 'columns' => ['name', 'categoria', 'precioVenta'], 'widths' => ['name' => '40%']]],
            ['op12', 'setDetailLayout', ['entity' => 'Producto', 'rows' => [
                ['cells' => [['type' => 'field', 'name' => 'name', 'width' => 6], ['type' => 'field', 'name' => 'categoria', 'width' => 6]]],
                ['cells' => [['type' => 'field', 'name' => 'precioVenta', 'width' => 6], ['type' => 'spacer', 'width' => 6]]],
            ]]],
            ['op13', 'enableCustomization', ['name' => 'Task']],
            ['op14', 'addField', ['entity' => 'Task', 'name' => 'prioridad', 'column' => 'prioridad', 'type' => 'string']],
        ]);

        self::assertSame([], self::keys($issues), self::messages($issues));
    }

    public function testFormulaIsValidatedAgainstSimulatedEntity(): void
    {
        $this->validatePlan([
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
            ['op2', 'addField', ['entity' => 'Producto', 'name' => 'precio', 'column' => 'precio', 'type' => 'decimal']],
            ['op3', 'createRelation', ['manyEntity' => 'Producto', 'oneEntity' => 'Account', 'belongsToName' => 'cliente', 'hasManyName' => 'productos', 'fkColumn' => 'cliente_id']],
            ['op4', 'setEntityFormula', ['entity' => 'Producto', 'script' => 'detail: upper(name)']],
        ]);

        self::assertCount(1, $this->validated);
        $meta = $this->validated[0]['meta'];
        self::assertSame('Producto', $meta->name);
        self::assertNotNull($meta->fieldByLogicalName('precio'), 'el campo creado antes debe verse en la entidad simulada');
        self::assertNotNull($meta->fieldByLogicalName('clienteId'), 'la FK de la relación debe verse en la entidad simulada');
        self::assertNotNull($meta->fieldByLogicalName('detail'), 'createEntity provisiona "detail"');
        self::assertNotNull($meta->relation('cliente'));
    }

    // ---------------------------------------------------------- V5 formato / V15

    public function testBadNamesAreV5(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'createEntity', ['name' => 'producto', 'table' => 'Producto']],
            ['op2', 'addField', ['entity' => 'Account', 'name' => 'Precio_Costo', 'column' => 'PrecioCosto', 'type' => 'string']],
        ]);

        self::assertSame(['op1:V5', 'op1:V5', 'op2:V5', 'op2:V5'], self::keys($issues));
    }

    public function testTooManyOperationsAndEntitiesAreV15(): void
    {
        $ops = [];
        for ($i = 1; $i <= 11; ++$i) {
            $ops[] = ['op' . $i, 'createEntity', ['name' => 'Ent' . $i, 'table' => 'ent' . $i]];
        }
        self::assertSame(['-:V15'], self::keys($this->validatePlan($ops)));

        $many = [];
        for ($i = 1; $i <= 61; ++$i) {
            $many[] = ['op' . $i, 'setListColumns', ['entity' => 'Account', 'columns' => ['name']]];
        }
        self::assertSame(['-:V15'], self::keys($this->validatePlan($many)));
    }

    // ----------------------------------------------------- V6 / V7 existencia y choques

    public function testEntityUsedBeforeItIsCreatedIsV6WithHint(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Producto', 'name' => 'precio', 'column' => 'precio', 'type' => 'decimal']],
            ['op2', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
        ]);

        self::assertSame(['op1:V6'], self::keys($issues));
        self::assertStringContainsString('op2', self::messages($issues));
    }

    public function testFieldOnNonCustomizableEntityIsV6(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Task', 'name' => 'prioridad', 'column' => 'prioridad', 'type' => 'string']],
        ]);
        self::assertSame(['op1:V6'], self::keys($issues));
        self::assertStringContainsString('enableCustomization', self::messages($issues));

        $later = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Task', 'name' => 'prioridad', 'column' => 'prioridad', 'type' => 'string']],
            ['op2', 'enableCustomization', ['name' => 'Task']],
        ]);
        self::assertSame(['op1:V6'], self::keys($later));
        self::assertStringContainsString('op2', self::messages($later));
    }

    public function testEnableCustomizationOnlyForCodeEntitiesNotYetOpen(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'enableCustomization', ['name' => 'Account']],
            ['op2', 'enableCustomization', ['name' => 'Task']],
            ['op3', 'enableCustomization', ['name' => 'Task']],
        ]);

        self::assertSame(['op1:V6', 'op3:V6'], self::keys($issues));
    }

    public function testCollisionsAreV7(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'createEntity', ['name' => 'Account', 'table' => 'otra']],
            ['op2', 'createEntity', ['name' => 'Producto', 'table' => 'account']],
            ['op3', 'addField', ['entity' => 'Account', 'name' => 'name', 'column' => 'nombre', 'type' => 'string']],
            ['op4', 'addField', ['entity' => 'Account', 'name' => 'apodo', 'column' => 'detail', 'type' => 'string']],
            ['op5', 'addField', ['entity' => 'Account', 'name' => 'creadoEn', 'column' => 'created_at', 'type' => 'string']],
            ['op6', 'addField', ['entity' => 'Account', 'name' => 'id', 'column' => 'ident', 'type' => 'string']],
        ]);

        self::assertSame(['op1:V7', 'op2:V7', 'op3:V7', 'op4:V7', 'op5:V7', 'op6:V7'], self::keys($issues));
    }

    public function testFieldNamedLikeRelationForeignKeyIsV7(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'createRelation', ['manyEntity' => 'Account', 'oneEntity' => 'Account', 'belongsToName' => 'padre', 'hasManyName' => 'hijos', 'fkColumn' => 'padre_id']],
            ['op2', 'addField', ['entity' => 'Account', 'name' => 'padreId', 'column' => 'otra_col', 'type' => 'string']],
        ]);

        self::assertSame(['op2:V7'], self::keys($issues));
    }

    // ------------------------------------------------------------ V9 / V10 campos

    public function testAFileFieldIsAcceptedButOnlyNullableAndWithoutDefault(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'foto', 'column' => 'foto', 'type' => 'file']],
            ['op2', 'addField', ['entity' => 'Account', 'name' => 'acta', 'column' => 'acta', 'type' => 'file', 'nullable' => false]],
            ['op3', 'addField', ['entity' => 'Account', 'name' => 'plano', 'column' => 'plano', 'type' => 'file', 'default' => 'x']],
        ]);

        $keys = self::keys($issues);
        self::assertNotContains('op1:V10', $keys);
        self::assertNotContains('op1:V9', $keys);
        self::assertContains('op2:V9', $keys);
        self::assertContains('op3:V9', $keys);
    }

    public function testNullabilityRulesAreV9(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'a', 'column' => 'a', 'type' => 'string', 'nullable' => false]],
            ['op2', 'addField', ['entity' => 'Account', 'name' => 'b', 'column' => 'b', 'type' => 'text', 'nullable' => false]],
            ['op3', 'addField', ['entity' => 'Account', 'name' => 'c', 'column' => 'c', 'type' => 'enum', 'default' => 'x']],
            ['op4', 'addField', ['entity' => 'Account', 'name' => 'd', 'column' => 'd', 'type' => 'int', 'default' => 'abc']],
            ['op5', 'addField', ['entity' => 'Account', 'name' => 'e', 'column' => 'e', 'type' => 'int', 'nullable' => false, 'default' => '0']],
        ]);

        $keys = self::keys($issues);
        self::assertContains('op1:V9', $keys);
        self::assertContains('op2:V9', $keys);
        self::assertContains('op3:V9', $keys);
        self::assertContains('op4:V9', $keys);
        self::assertNotContains('op5:V9', $keys);
    }

    public function testTypeSpecificOptionsAreV10(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'a', 'column' => 'a', 'type' => 'link']],
            ['op2', 'addField', ['entity' => 'Account', 'name' => 'b', 'column' => 'b', 'type' => 'string', 'linkTemplate' => 'url']],
            ['op3', 'addField', ['entity' => 'Account', 'name' => 'c', 'column' => 'c', 'type' => 'string', 'datePrecision' => 'month']],
            ['op4', 'addField', ['entity' => 'Account', 'name' => 'd', 'column' => 'd', 'type' => 'string', 'validationPattern' => '(sin cerrar']],
            ['op5', 'addField', ['entity' => 'Account', 'name' => 'e', 'column' => 'e', 'type' => 'int', 'validationPattern' => '^a$']],
            ['op6', 'addField', ['entity' => 'Account', 'name' => 'f', 'column' => 'f', 'type' => 'moneda']],
            ['op7', 'addField', ['entity' => 'Account', 'name' => 'g', 'column' => 'g', 'type' => 'link', 'linkTemplate' => 'url']],
        ]);

        self::assertSame(['op1:V10', 'op2:V10', 'op3:V10', 'op4:V10', 'op5:V10', 'op6:V10'], self::keys($issues));
    }

    public function testCurrencyFieldNeedsMonedaEntity(): void
    {
        $snapshot = SchemaSnapshot::fromEntities([
            self::entity('Account', 'account', false, true, [self::field('name', 'name')]),
        ]);

        $issues = $this->validatePlan([
            ['op1', 'addCurrencyField', ['entity' => 'Account', 'baseName' => 'precio', 'baseColumn' => 'precio']],
        ], $snapshot);

        self::assertSame(['op1:V6'], self::keys($issues));
    }

    public function testCurrencyFieldCreatesItsThreeFields(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addCurrencyField', ['entity' => 'Account', 'baseName' => 'precio', 'baseColumn' => 'precio']],
            ['op2', 'setListColumns', ['entity' => 'Account', 'columns' => ['name', 'precio', 'precioMonedaId', 'precioConvertido']]],
        ]);

        self::assertSame([], self::keys($issues), self::messages($issues));
    }

    // -------------------------------------------------------------- V11 listas

    public function testEnumValueRulesAreV11(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'tipo', 'column' => 'tipo', 'type' => 'enum']],
            ['op2', 'addEnumValue', ['entity' => 'Account', 'field' => 'tipo', 'value' => 'a', 'label' => 'A']],
            ['op3', 'addEnumValue', ['entity' => 'Account', 'field' => 'tipo', 'value' => 'a', 'label' => 'Otra A']],
            ['op4', 'addEnumValue', ['entity' => 'Account', 'field' => 'name', 'value' => 'x', 'label' => 'X']],
            ['op5', 'setFieldEnumSource', ['entity' => 'Account', 'field' => 'tipo', 'sourceEntity' => 'Moneda']],
            ['op6', 'addField', ['entity' => 'Account', 'name' => 'divisa', 'column' => 'divisa', 'type' => 'enum']],
            ['op7', 'setFieldEnumSource', ['entity' => 'Account', 'field' => 'divisa', 'sourceEntity' => 'Moneda']],
            ['op8', 'addEnumValue', ['entity' => 'Account', 'field' => 'divisa', 'value' => 'x', 'label' => 'X']],
            ['op9', 'setFieldEnumSource', ['entity' => 'Account', 'field' => 'name', 'sourceEntity' => 'Nope']],
        ]);

        self::assertSame(['op3:V11', 'op4:V11', 'op5:V11', 'op8:V11', 'op9:V6'], self::keys($issues));
    }

    public function testRequiredOnMissingFieldIsV8(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'setFieldRequired', ['entity' => 'Account', 'field' => 'noExiste', 'required' => true]],
        ]);

        self::assertSame(['op1:V8'], self::keys($issues));
    }

    // ------------------------------------------------- valor por defecto con expresión

    public function testDefaultExpressionWithLookupIsAccepted(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'setFieldDefaultExpression', ['entity' => 'Account', 'field' => 'detail', 'expression' => "lookup('Task', {assignedUserId: currentUser(), name: 'abierto'})"]],
        ]);

        self::assertSame([], self::keys($issues));
    }

    public function testDefaultExpressionRulesAreV6V8AndV13(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'setFieldDefaultExpression', ['entity' => 'Account', 'field' => 'noExiste', 'expression' => "'x'"]],
            ['op2', 'setFieldDefaultExpression', ['entity' => 'Account', 'field' => 'detail', 'expression' => "lookup('NoExiste', {a: 1})"]],
            ['op3', 'setFieldDefaultExpression', ['entity' => 'Account', 'field' => 'detail', 'expression' => "lookup('Task', {"]],
            ['op4', 'setFieldDefaultExpression', ['entity' => 'Account', 'field' => 'detail', 'expression' => '   ']],
        ]);

        self::assertSame(['op1:V8', 'op2:V6', 'op3:V13', 'op4:V13'], self::keys($issues));
    }

    // ------------------------------------------------- dependencias entre campos

    /** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private static function planWithStatusList(): array
    {
        return [
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'estado', 'column' => 'estado', 'type' => 'enum']],
            ['op2', 'addEnumValue', ['entity' => 'Account', 'field' => 'estado', 'value' => 'rechazado', 'label' => 'Rechazado']],
            ['op3', 'addEnumValue', ['entity' => 'Account', 'field' => 'estado', 'value' => 'abierto', 'label' => 'Abierto']],
            ['op4', 'addField', ['entity' => 'Account', 'name' => 'motivo', 'column' => 'motivo', 'type' => 'string']],
            ['op5', 'addField', ['entity' => 'Account', 'name' => 'urgente', 'column' => 'urgente', 'type' => 'bool']],
        ];
    }

    public function testFieldDependenciesOverListBoolAndPlainFieldsAreAccepted(): void
    {
        $issues = $this->validatePlan([...self::planWithStatusList(), ['op6', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [
            ['field' => 'motivo', 'effect' => 'visible', 'whenField' => 'estado', 'operator' => 'equals', 'values' => ['rechazado']],
            ['field' => 'motivo', 'effect' => 'required', 'whenField' => 'estado', 'operator' => 'in', 'values' => ['rechazado', 'abierto']],
            ['field' => 'detail', 'effect' => 'visible', 'whenField' => 'urgente', 'operator' => 'equals', 'values' => ['1']],
            ['field' => 'name', 'effect' => 'visible', 'whenField' => 'motivo', 'operator' => 'notEmpty', 'values' => []],
        ]]]]);

        self::assertSame([], self::keys($issues), self::messages($issues));
    }

    public function testADependencyCanDependOnTheRecordState(): void
    {
        $rule = static fn (array $over): array => array_merge(['field' => 'detail', 'effect' => 'readonly', 'whenField' => '@record', 'operator' => 'equals', 'values' => ['new']], $over);

        $ok = $this->validatePlan([...self::planWithStatusList(), ['op6', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [$rule([])]]]]);
        self::assertSame([], self::keys($ok), self::messages($ok));

        $bad = $this->validatePlan([...self::planWithStatusList(), ['op6', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [$rule(['values' => ['maybe']])]]]]);
        self::assertSame(['op6:V14'], self::keys($bad));
    }

    public function testReadOnlyEffectAndTheSetFieldReadOnlyOperationAreAccepted(): void
    {
        $issues = $this->validatePlan([...self::planWithStatusList(), ['op6', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [
            ['field' => 'detail', 'effect' => 'readonly', 'whenField' => 'estado', 'operator' => 'equals', 'values' => ['abierto']],
        ]]], ['op7', 'setFieldReadOnly', ['entity' => 'Account', 'field' => 'motivo', 'readOnly' => true]]]);

        self::assertSame([], self::keys($issues), self::messages($issues));

        $issues = $this->validatePlan([['op1', 'setFieldReadOnly', ['entity' => 'Account', 'field' => 'noExiste', 'readOnly' => true]]]);
        self::assertSame(['op1:V8'], self::keys($issues));
    }

    public function testAnActionsFieldWithItsRulesIsAccepted(): void
    {
        $offer = ['type' => 'updateRecord', 'answerBy' => ['all' => true], 'set' => [['field' => 'acciones', 'value' => ['approve', 'reject']]]];
        $cells = ['type' => 'updateRecord', 'set' => [
            ['field' => 'acciones.approve.color', 'value' => '#2fb344'],
            ['field' => 'acciones.approve.value', 'formula' => 'name'],
        ]];
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'acciones', 'column' => 'acciones', 'type' => 'actions', 'extraColumns' => "color,Color\nvalue,Valor,number"]],
            ['op2', 'addAutomationRule', ['entity' => 'Account', 'name' => 'Ofrecer', 'event' => 'afterCreate', 'conditions' => [], 'actions' => [$offer, $cells, self::presentation('acciones', ['approve', 'reject'])]]],
            ['op3', 'addAutomationRule', ['entity' => 'Account', 'name' => 'Aprobado', 'event' => 'afterUpdate', 'conditions' => [
                ['field' => 'acciones', 'operator' => 'changed'],
                ['operator' => 'formula', 'expression' => "chosenAction(acciones) == 'approve'"],
            ], 'actions' => [['type' => 'updateRecord', 'set' => [['field' => 'detail', 'formula' => "actionCell(acciones, 'approve', 'value')"]]]]]],
        ]);

        self::assertSame([], self::keys($issues), self::messages($issues));
    }

    public function testTheTemporaryValueLivesInTheButtonCell(): void
    {
        $set = static fn (array $items): array => ['type' => 'updateRecord', 'set' => $items];
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'acciones', 'column' => 'acciones', 'type' => 'actions', 'extraColumns' => 'value,Valor,number']],
            ['op2', 'addField', ['entity' => 'Account', 'name' => 'descuento', 'column' => 'descuento', 'type' => 'decimal']],
            ['op3', 'addAutomationRule', ['entity' => 'Account', 'name' => 'Ofrecer', 'event' => 'afterUpdate', 'conditions' => [
                ['operator' => 'formula', 'expression' => 'descuento > 10'],
                ['field' => 'acciones', 'operator' => 'empty'],
            ], 'actions' => [
                ['type' => 'updateRecord', 'answerBy' => ['usersFormula' => 'name'], 'set' => [['field' => 'acciones', 'value' => ['accept', 'reject']]]],
                $set([['field' => 'acciones.accept.value', 'formula' => 'descuento']]),
                $set([['field' => 'descuento', 'value' => 0]]),
                self::presentation('acciones', ['accept', 'reject']),
            ]]],
            ['op4', 'addAutomationRule', ['entity' => 'Account', 'name' => 'Aceptar', 'event' => 'afterUpdate', 'conditions' => [
                ['field' => 'acciones', 'operator' => 'changed'],
                ['operator' => 'formula', 'expression' => "chosenAction(acciones) == 'accept'"],
            ], 'actions' => [$set([['field' => 'descuento', 'formula' => "actionCell(acciones, 'accept', 'value')"]])]]],
        ]);

        self::assertSame([], self::keys($issues), self::messages($issues));
    }

    public function testOfferingButtonsWithoutSayingWhoMayAnswerIsRejected(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'acciones', 'column' => 'acciones', 'type' => 'actions', 'extraColumns' => 'value,Valor,number']],
            ['op2', 'addAutomationRule', ['entity' => 'Account', 'name' => 'Ofrecer', 'event' => 'afterUpdate', 'conditions' => [], 'actions' => [
                ['type' => 'updateRecord', 'set' => [['field' => 'acciones', 'value' => ['accept', 'reject']]]],
                self::presentation('acciones', ['accept', 'reject']),
            ]]],
        ]);

        self::assertSame(['op2:V17'], self::keys($issues), self::messages($issues));
        self::assertStringContainsString('answerBy', self::messages($issues));
    }

    public function testButtonsOfferedAsJsonTextAndNumbersAsTextAreAccepted(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'acciones', 'column' => 'acciones', 'type' => 'actions', 'extraColumns' => 'value,Valor,number']],
            ['op2', 'addField', ['entity' => 'Account', 'name' => 'descuento', 'column' => 'descuento', 'type' => 'decimal']],
            ['op3', 'addAutomationRule', ['entity' => 'Account', 'name' => 'Ofrecer', 'event' => 'afterUpdate', 'conditions' => [], 'actions' => [
                ['type' => 'updateRecord', 'answerBy' => ['roles' => ['role-admin']], 'set' => [['field' => 'acciones', 'value' => '["accept","reject"]']]],
                ['type' => 'updateRecord', 'set' => [['field' => 'descuento', 'value' => '0']]],
                self::presentation('acciones', ['accept', 'reject']),
            ]]],
        ]);

        self::assertSame([], self::keys($issues), self::messages($issues));
    }

    public function testOfferingButtonsWithoutLabelColorAndTitleIsRejected(): void
    {
        $field = ['op1', 'addField', ['entity' => 'Account', 'name' => 'acciones', 'column' => 'acciones', 'type' => 'actions']];
        $offer = ['type' => 'updateRecord', 'set' => [['field' => 'acciones', 'value' => ['accept', 'reject']]]];
        $rule = static fn (array $actions): array => ['op2', 'addAutomationRule', ['entity' => 'Account', 'name' => 'R', 'event' => 'afterCreate', 'conditions' => [], 'actions' => $actions]];

        $messages = self::messages($this->validatePlan([$field, $rule([$offer])]));
        self::assertStringContainsString('acciones.accept.label', $messages);
        self::assertStringContainsString('acciones.reject.color', $messages);
        self::assertStringContainsString('título', $messages);

        // Labels and colors without a title: only the title is missing.
        $partial = [$offer, ['type' => 'updateRecord', 'set' => [
            ['field' => 'acciones.accept.label', 'value' => 'Aceptar'], ['field' => 'acciones.accept.color', 'value' => '#2fb344'],
            ['field' => 'acciones.reject.label', 'value' => 'Rechazar'], ['field' => 'acciones.reject.color', 'value' => '#d63939'],
        ]]];
        $messages = self::messages($this->validatePlan([$field, $rule($partial)]));
        self::assertStringNotContainsString('.label', $messages);
        self::assertStringContainsString('título', $messages);
    }

    public function testACallConnectorActionMustNameARealConnectorAndOperation(): void
    {
        $connectors = new \Xplaya\Tests\Unit\Access\Automation\Support\FakeConnectors();
        $rule = static fn (array $action): array => ['op1', 'addAutomationRule', ['entity' => 'Account', 'name' => 'Avisar', 'event' => 'afterUpdate', 'conditions' => [], 'actions' => [$action + [
            'type' => 'callConnector', 'connector' => 'tickets', 'operation' => 'cambiarEstado',
            'params' => [['field' => 'id', 'formula' => 'id'], ['field' => 'estado', 'value' => 'Listo']],
        ]]]];

        self::assertSame([], $this->validatePlan([$rule([])], null, $connectors));
        self::assertNotSame([], $this->validatePlan([$rule(['connector' => 'inventado'])], null, $connectors));
        self::assertNotSame([], $this->validatePlan([$rule(['operation' => 'inventada'])], null, $connectors));
        self::assertNotSame([], $this->validatePlan([$rule(['params' => [['field' => 'id', 'formula' => 'id']]])], null, $connectors), 'a required parameter is missing');
    }

    /** @param list<string> $codes @return array<string, mixed> */
    private static function presentation(string $field, array $codes): array
    {
        $set = [];
        foreach ($codes as $code) {
            $set[] = ['field' => "{$field}.{$code}.label", 'value' => ucfirst($code)];
            $set[] = ['field' => "{$field}.{$code}.color", 'value' => '#2fb344'];
        }
        $set[] = ['field' => "{$field}.{$codes[0]}.title", 'value' => 'Elige una opción'];

        return ['type' => 'updateRecord', 'set' => $set];
    }

    public function testAnActionsFieldRejectsBadOptionsAndAnUndeclaredColumn(): void
    {
        $field = static fn (array $extra): array => ['op1', 'addField', ['entity' => 'Account', 'name' => 'acciones', 'column' => 'acciones', 'type' => 'actions'] + $extra];

        self::assertContains('op1:V9', self::keys($this->validatePlan([$field(['nullable' => false, 'default' => 'x'])])));
        self::assertContains('op1:V10', self::keys($this->validatePlan([$field(['extraColumns' => 'code,Código'])])));
        self::assertContains('op1:V10', self::keys($this->validatePlan([$field(['extraColumns' => 'value,Valor,hexa'])])));
        self::assertContains('op1:V10', self::keys($this->validatePlan([['op1', 'addField', ['entity' => 'Account', 'name' => 'nota', 'column' => 'nota', 'type' => 'string', 'extraColumns' => 'color,Color']]])));

        $issues = $this->validatePlan([
            $field([]),
            ['op2', 'addAutomationRule', ['entity' => 'Account', 'name' => 'R', 'event' => 'afterCreate', 'conditions' => [], 'actions' => [
                ['type' => 'updateRecord', 'set' => [['field' => 'acciones.approve.value', 'value' => '5']]],
            ]]],
        ]);
        self::assertNotSame([], $issues, 'una columna que el campo no declaró debe rechazarse');
    }

    public function testSetFieldActionsTurnsAListFieldIntoAButtonPaletteAndClearsIt(): void
    {
        $issues = $this->validatePlan([...self::planWithStatusList(),
            ['op6', 'setFieldActions', ['entity' => 'Account', 'field' => 'estado', 'responseField' => 'motivo']],
        ]);
        self::assertSame([], self::keys($issues), self::messages($issues));

        $issues = $this->validatePlan([...self::planWithStatusList(),
            ['op6', 'setFieldActions', ['entity' => 'Account', 'field' => 'estado', 'responseField' => 'motivo']],
            ['op7', 'setFieldActions', ['entity' => 'Account', 'field' => 'estado']],
        ]);
        self::assertSame([], self::keys($issues), self::messages($issues));
    }

    public function testSetFieldActionsRejectsInvalidCombinations(): void
    {
        // El campo de botones no es una Lista.
        $issues = $this->validatePlan([...self::planWithStatusList(),
            ['op6', 'setFieldActions', ['entity' => 'Account', 'field' => 'motivo', 'responseField' => 'detail']],
        ]);
        self::assertSame(['op6:V11'], self::keys($issues));

        // La respuesta no es de texto.
        $issues = $this->validatePlan([...self::planWithStatusList(),
            ['op6', 'setFieldActions', ['entity' => 'Account', 'field' => 'estado', 'responseField' => 'urgente']],
        ]);
        self::assertSame(['op6:V11'], self::keys($issues));

        // La respuesta es el propio campo.
        $issues = $this->validatePlan([...self::planWithStatusList(),
            ['op6', 'setFieldActions', ['entity' => 'Account', 'field' => 'estado', 'responseField' => 'estado']],
        ]);
        self::assertSame(['op6:V11'], self::keys($issues));

        // La respuesta no existe.
        $issues = $this->validatePlan([...self::planWithStatusList(),
            ['op6', 'setFieldActions', ['entity' => 'Account', 'field' => 'estado', 'responseField' => 'noExiste']],
        ]);
        self::assertSame(['op6:V8'], self::keys($issues));

        // La respuesta ya pertenece a otra botonera.
        $issues = $this->validatePlan([...self::planWithStatusList(),
            ['op6', 'addField', ['entity' => 'Account', 'name' => 'otra', 'column' => 'otra', 'type' => 'enum']],
            ['op7', 'setFieldActions', ['entity' => 'Account', 'field' => 'estado', 'responseField' => 'motivo']],
            ['op8', 'setFieldActions', ['entity' => 'Account', 'field' => 'otra', 'responseField' => 'motivo']],
        ]);
        self::assertSame(['op8:V11'], self::keys($issues));
    }

    public function testARelationCreatedByThePlanCanBeLockedWithTheReadOnlyEffectOnly(): void
    {
        $entity = ['op6', 'createEntity', ['name' => 'Pedido', 'table' => 'pedido']];
        $relation = ['op7', 'createRelation', ['manyEntity' => 'Pedido', 'oneEntity' => 'Account', 'belongsToName' => 'cuenta', 'hasManyName' => 'pedidos', 'fkColumn' => 'cuenta_id']];

        $issues = $this->validatePlan([...self::planWithStatusList(), $entity, $relation, ['op8', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [
            ['field' => 'pedidos', 'effect' => 'readonly', 'whenField' => 'estado', 'operator' => 'equals', 'values' => ['abierto']],
        ]]]]);
        self::assertSame([], self::keys($issues), self::messages($issues));

        $issues = $this->validatePlan([...self::planWithStatusList(), $entity, $relation, ['op8', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [
            ['field' => 'pedidos', 'effect' => 'visible', 'whenField' => 'estado', 'operator' => 'equals', 'values' => ['abierto']],
        ]]]]);
        self::assertSame(['op8:V14'], self::keys($issues), 'una relación no se oculta ni se exige');

        $issues = $this->validatePlan([...self::planWithStatusList(), ['op6', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [
            ['field' => 'pedidos', 'effect' => 'readonly', 'whenField' => 'estado', 'operator' => 'equals', 'values' => ['abierto']],
        ]]]]);
        self::assertSame(['op6:V14'], self::keys($issues), 'una relación que el plan no creó no existe todavía');
    }

    public function testFieldDependenciesRejectValuesOutsideTheReferenceFieldsSet(): void
    {
        $issues = $this->validatePlan([...self::planWithStatusList(), ['op6', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [
            ['field' => 'motivo', 'effect' => 'visible', 'whenField' => 'estado', 'operator' => 'equals', 'values' => ['inventado']],
        ]]]]);
        self::assertSame(['op6:V14'], self::keys($issues));

        $issues = $this->validatePlan([...self::planWithStatusList(), ['op6', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [
            ['field' => 'detail', 'effect' => 'visible', 'whenField' => 'motivo', 'operator' => 'equals', 'values' => ['x']],
        ]]]]);
        self::assertSame(['op6:V14'], self::keys($issues), 'un campo de texto solo se compara con vacío / con valor');

        $issues = $this->validatePlan([...self::planWithStatusList(), ['op6', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [
            ['field' => 'detail', 'effect' => 'visible', 'whenField' => 'urgente', 'operator' => 'equals', 'values' => ['quizás']],
        ]]]]);
        self::assertSame(['op6:V14'], self::keys($issues), 'un Sí/No solo se compara con 1 o 0');
    }

    public function testFieldDependenciesRejectUnknownFieldsSelfAndCyclesAndBadEffects(): void
    {
        $issues = $this->validatePlan([...self::planWithStatusList(), ['op6', 'setFieldDependencies', ['entity' => 'Account', 'rules' => [
            ['field' => 'noExiste', 'effect' => 'visible', 'whenField' => 'estado', 'operator' => 'notEmpty'],
            ['field' => 'motivo', 'effect' => 'visible', 'whenField' => 'motivo', 'operator' => 'notEmpty'],
            ['field' => 'motivo', 'effect' => 'brillar', 'whenField' => 'estado', 'operator' => 'notEmpty'],
            ['field' => 'detail', 'effect' => 'visible', 'whenField' => 'name', 'operator' => 'notEmpty'],
            ['field' => 'name', 'effect' => 'visible', 'whenField' => 'detail', 'operator' => 'notEmpty'],
        ]]]]);

        self::assertSame(['op6:V14', 'op6:V14', 'op6:V14', 'op6:V14'], self::keys($issues), self::messages($issues));
        self::assertStringContainsString('ciclo', self::messages($issues));
    }

    // ------------------------------------------------------------ V12 relaciones

    public function testRelationRulesAreV12(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'createRelation', ['manyEntity' => 'Account', 'oneEntity' => 'Account', 'belongsToName' => 'padre', 'hasManyName' => 'padre', 'fkColumn' => 'padre_id']],
            ['op2', 'createRelation', ['manyEntity' => 'Account', 'oneEntity' => 'Account', 'belongsToName' => 'name', 'hasManyName' => 'hijos', 'fkColumn' => 'padre_id']],
            ['op3', 'createManyToManyRelation', ['entityA' => 'Account', 'nameOnA' => 'amigos', 'entityB' => 'Account', 'nameOnB' => 'amigos', 'viaTable' => 'account_amigo']],
            ['op4', 'createManyToManyRelation', ['entityA' => 'Account', 'nameOnA' => 'rivales', 'entityB' => 'Account', 'nameOnB' => 'enemigos', 'viaTable' => 'account']],
        ]);

        self::assertSame(['op1:V12', 'op2:V12', 'op3:V12', 'op4:V7'], self::keys($issues));
    }

    public function testRelationOnUnopenedCodeEntityIsV6(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'createRelation', ['manyEntity' => 'Task', 'oneEntity' => 'Account', 'belongsToName' => 'cliente', 'hasManyName' => 'tareas', 'fkColumn' => 'cliente_id']],
        ]);

        self::assertSame(['op1:V6'], self::keys($issues));
    }

    // --------------------------------------------------------------- V13 fórmulas

    public function testFormulaThatWouldEraseCurrencyLineIsV13(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addCurrencyField', ['entity' => 'Account', 'baseName' => 'precio', 'baseColumn' => 'precio']],
            ['op2', 'setEntityFormula', ['entity' => 'Account', 'script' => 'detail: upper(name)']],
        ]);

        self::assertSame(['op2:V13'], self::keys($issues));
        self::assertStringContainsString('precioConvertido', self::messages($issues));
        self::assertStringContainsString('related("precioMonedaId")', self::messages($issues), 'el mensaje trae la línea completa que hay que copiar');
    }

    public function testFormulaMissingSeveralCurrencyLinesIsReportedOnceWithAllOfThem(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'addCurrencyField', ['entity' => 'Account', 'baseName' => 'precio', 'baseColumn' => 'precio']],
            ['op2', 'addCurrencyField', ['entity' => 'Account', 'baseName' => 'costo', 'baseColumn' => 'costo']],
            ['op3', 'setEntityFormula', ['entity' => 'Account', 'script' => 'detail: upper(name)']],
        ]);

        self::assertSame(['op3:V13'], self::keys($issues));
        self::assertStringContainsString('precioConvertido', self::messages($issues));
        self::assertStringContainsString('costoConvertido', self::messages($issues));
    }

    public function testRelatedOnCollectionRelationIsV13(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'createRelation', ['manyEntity' => 'Account', 'oneEntity' => 'Account', 'belongsToName' => 'padre', 'hasManyName' => 'hijos', 'fkColumn' => 'padre_id']],
            ['op2', 'setEntityFormula', ['entity' => 'Account', 'script' => "detail: related('hijos')"]],
            ['op3', 'setEntityFormula', ['entity' => 'Account', 'script' => "detail: related('padre') ? related('padre')['name'] : null"]],
        ]);

        self::assertSame(['op2:V13'], self::keys($issues));
    }

    public function testEvaluatorFailureIsForwardedAsV13(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'setEntityFormula', ['entity' => 'Account', 'script' => 'detail: BOOM']],
        ]);

        self::assertSame(['op1:V13'], self::keys($issues));
        self::assertStringContainsString('boom', self::messages($issues));
    }

    // ----------------------------------------------------------------- V14 vistas

    public function testListColumnRulesAreV14(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'setListColumns', ['entity' => 'Account', 'columns' => ['name', 'nope']]],
            ['op2', 'setListColumns', ['entity' => 'Account', 'columns' => ['name', 'name']]],
            ['op3', 'setListColumns', ['entity' => 'Account', 'columns' => ['name'], 'widths' => ['detail' => '10%']]],
            ['op4', 'setSmallListColumns', ['entity' => 'Account', 'columns' => ['name'], 'widths' => ['name' => 'ancho']]],
            ['op5', 'setSmallListColumns', ['entity' => 'Account', 'columns' => ['name'], 'widths' => ['name' => '120px']]],
        ]);

        self::assertSame(['op1:V14', 'op2:V14', 'op3:V14', 'op4:V14'], self::keys($issues));
    }

    public function testDetailLayoutRulesAreV14(): void
    {
        $cell = static fn (string $name, int $w): array => ['type' => 'field', 'name' => $name, 'width' => $w];

        $issues = $this->validatePlan([
            ['op1', 'setDetailLayout', ['entity' => 'Account', 'rows' => [['cells' => [$cell('name', 8), $cell('detail', 5)]]]]],
            ['op2', 'setDetailLayout', ['entity' => 'Account', 'rows' => [['cells' => [$cell('name', 6)]], ['cells' => [$cell('name', 6)]]]]],
            ['op3', 'setDetailLayout', ['entity' => 'Account', 'rows' => [['cells' => [$cell('name', 0)]]]]],
            ['op4', 'setDetailLayout', ['entity' => 'Account', 'rows' => [['cells' => [$cell('nope', 6)]]]]],
            ['op5', 'setSmallDetailLayout', ['entity' => 'Account', 'rows' => [['cells' => []]]]],
            ['op6', 'setSmallDetailLayout', ['entity' => 'Account', 'rows' => [['cells' => [$cell('name', 12)]]]]],
            ['op7', 'setDetailLayout', ['entity' => 'Account', 'rows' => []]],
        ]);

        self::assertSame(['op1:V14', 'op2:V14', 'op3:V14', 'op4:V14', 'op5:V14'], self::keys($issues));
    }

    // ------------------------------------------------------------------ cascadas

    public function testFailureDoesNotCascadeIntoDependentOperations(): void
    {
        $issues = $this->validatePlan([
            ['op1', 'createEntity', ['name' => 'producto', 'table' => 'producto']],
            ['op2', 'addField', ['entity' => 'producto', 'name' => 'precio', 'column' => 'precio', 'type' => 'decimal']],
            ['op3', 'setListColumns', ['entity' => 'producto', 'columns' => ['precio']]],
        ]);

        // La causa raíz es op1: lo que depende de "producto" no repite "no existe".
        $keys = self::keys($issues);
        self::assertContains('op1:V5', $keys);
        self::assertNotContains('op2:V6', $keys);
        self::assertNotContains('op3:V6', $keys);
    }

    public function testFailedFieldDoesNotCascadeIntoListColumnsAndDetailLayout(): void
    {
        $cell = static fn (string $field, int $width): array => ['type' => 'field', 'name' => $field, 'width' => $width];

        $issues = $this->validatePlan([
            // Tipo inexistente: el campo no se crea, pero el error es solo de op1.
            ['op1', 'addField', ['entity' => 'Account', 'name' => 'precio', 'column' => 'precio', 'type' => 'noExiste']],
            ['op2', 'setListColumns', ['entity' => 'Account', 'columns' => ['name', 'precio']]],
            ['op3', 'setDetailLayout', ['entity' => 'Account', 'rows' => [['cells' => [$cell('precio', 12)]]]]],
        ]);

        $keys = self::keys($issues);
        self::assertSame(1, count(array_filter($keys, static fn (string $k): bool => str_starts_with($k, 'op1:'))), self::messages($issues));
        self::assertSame([], array_values(array_filter($keys, static fn (string $k): bool => str_starts_with($k, 'op2:') || str_starts_with($k, 'op3:'))), self::messages($issues));
    }

    // ------------------------------------------------------------ ejemplos de la pantalla

    /** @param array<int, string> $reservedTables */
    private function checkSample(string $file, array $reservedTables = []): array
    {
        $json = file_get_contents(__DIR__ . '/../../../../../packages/xplaya-core/src/Resources/setup_ia/' . $file);
        self::assertNotFalse($json);

        $parsed = (new SetupPlanParser())->parse($json);
        self::assertTrue($parsed->isValid(), 'el ejemplo debe pasar el parser');
        self::assertNotNull($parsed->plan);

        $snapshot = $reservedTables === [] ? self::snapshot() : SchemaSnapshot::fromEntities(array_values(self::snapshot()->entities()), true, $reservedTables);

        return (new SetupPlanValidator($this->formulas, RealExpressions::make()))->validate($parsed->plan, $snapshot);
    }

    public function testButcherSampleIsValidOnACleanSchema(): void
    {
        self::assertSame([], self::keys($this->checkSample('ejemplo-carniceria.json')));
    }

    public function testErrorSampleShowsItsIntendedErrorsOnACleanSchema(): void
    {
        $codes = array_values(array_unique(array_map(static fn (string $k): string => explode(':', $k)[1], self::keys($this->checkSample('ejemplo-con-errores.json')))));
        sort($codes);

        // Sin "ya existe" (V7): el ejemplo usa nombres propios y no choca con el de carnicería.
        self::assertSame(['V13', 'V14', 'V6', 'V8', 'V9'], $codes);
    }

    public function testSystemTableSampleIsRejectedOnlyWhenTheSystemTableIsKnown(): void
    {
        // Sin conocer las tablas del sistema, el plan pasaría y fallaría al ejecutar.
        self::assertSame([], self::keys($this->checkSample('ejemplo-tabla-del-sistema.json')));
        // Con la tabla reservada, solo op3 (que la usa) queda marcada; op4 no repite el error en cascada.
        self::assertSame(['op3:V7'], self::keys($this->checkSample('ejemplo-tabla-del-sistema.json', ['label', 'menu_item'])));
    }

    public function testManyToManyJunctionTableCannotReuseASystemTable(): void
    {
        $snapshot = SchemaSnapshot::fromEntities(array_values(self::snapshot()->entities()), true, ['label']);
        $parsed = (new SetupPlanParser())->parse(json_encode([
            'version' => 1, 'resumen' => 'x', 'supuestos' => [], 'noSoportado' => [],
            'operaciones' => [['id' => 'op1', 'op' => 'createManyToManyRelation', 'motivo' => 'x', 'args' => [
                'entityA' => 'Account', 'nameOnA' => 'tags', 'entityB' => 'Account', 'nameOnB' => 'taggedBy', 'viaTable' => 'label',
            ]]],
        ], JSON_THROW_ON_ERROR));
        self::assertNotNull($parsed->plan);

        $issues = (new SetupPlanValidator($this->formulas, RealExpressions::make()))->validate($parsed->plan, $snapshot);

        self::assertSame(['op1:V7'], array_map(static fn (PlanIssue $i): string => ($i->operationId ?? '-') . ':' . $i->code, $issues), self::messages($issues));
    }

    // ------------------------------------------------------------ módulo del menú (V16)

    /**
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $ops
     * @param array{nombre: string}|null $module
     * @return array<int, PlanIssue>
     */
    private function validateWithModule(array $ops, ?array $module): array
    {
        $plan = [
            'version' => 1,
            'resumen' => 'plan de prueba',
            'operaciones' => array_map(
                static fn (array $o): array => ['id' => $o[0], 'op' => $o[1], 'motivo' => 'prueba', 'args' => (object) $o[2]],
                $ops,
            ),
            'supuestos' => [],
            'noSoportado' => [],
        ];
        if ($module !== null) {
            $plan['modulo'] = $module;
        }

        $parsed = (new SetupPlanParser())->parse(json_encode($plan, JSON_THROW_ON_ERROR));
        self::assertNotNull($parsed->plan, 'el plan de prueba debe pasar el parser');

        return (new SetupPlanValidator($this->formulas, RealExpressions::make()))->validate($parsed->plan, self::snapshot());
    }

    public function testEntitiesCreatedByThePlanCanJoinTheModule(): void
    {
        $issues = $this->validateWithModule([
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
            ['op2', 'addEntityToModule', ['entity' => 'Producto']],
        ], ['nombre' => 'Carnicería']);

        self::assertSame([], self::keys($issues), self::messages($issues));
    }

    public function testAddEntityToModuleNeedsTheModuleToBeDeclared(): void
    {
        $issues = $this->validateWithModule([
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
            ['op2', 'addEntityToModule', ['entity' => 'Producto']],
        ], null);

        self::assertSame(['op2:V16'], self::keys($issues));
    }

    public function testAddEntityToModuleCannotRunBeforeTheEntityExists(): void
    {
        $issues = $this->validateWithModule([
            ['op1', 'addEntityToModule', ['entity' => 'Producto']],
            ['op2', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
        ], ['nombre' => 'Carnicería']);

        self::assertSame(['op1:V6'], self::keys($issues));
    }

    public function testTheSameEntityCannotJoinTheModuleTwice(): void
    {
        $issues = $this->validateWithModule([
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
            ['op2', 'addEntityToModule', ['entity' => 'Producto']],
            ['op3', 'addEntityToModule', ['entity' => 'Producto']],
        ], ['nombre' => 'Carnicería']);

        self::assertSame(['op3:V16'], self::keys($issues));
        self::assertStringContainsString('op2', self::messages($issues));
    }
}
