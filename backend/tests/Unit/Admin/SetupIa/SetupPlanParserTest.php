<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin\SetupIa;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Admin\SetupIa\PlanIssue;
use Xplaya\Core\Admin\SetupIa\SetupPlanParser;

/**
 * V1-V4 del contrato del Setup IA: que el texto sea un plan bien armado
 * (JSON, forma, operaciones del catálogo, argumentos completos, ids únicos)
 * antes de mirar el esquema. PHP puro: sin contenedor ni base.
 */
final class SetupPlanParserTest extends TestCase
{
    /** @param array<string, mixed> $override */
    private function json(array $override = []): string
    {
        return json_encode(array_merge([
            'version' => 1,
            'resumen' => 'Inventario de carnicería',
            'operaciones' => [
                ['id' => 'op1', 'op' => 'createEntity', 'motivo' => 'Los productos', 'args' => ['name' => 'Producto', 'table' => 'producto']],
            ],
            'supuestos' => [],
            'noSoportado' => [],
        ], $override), JSON_THROW_ON_ERROR);
    }

    /** @return array<int, string> */
    private function codes(string $json): array
    {
        $result = (new SetupPlanParser())->parse($json);

        return array_map(static fn (PlanIssue $i): string => $i->code, $result->issues);
    }

    public function testValidPlanParses(): void
    {
        $result = (new SetupPlanParser())->parse($this->json());

        self::assertTrue($result->isValid());
        self::assertNotNull($result->plan);
        self::assertSame('Inventario de carnicería', $result->plan->summary);
        self::assertCount(1, $result->plan->operations);
        self::assertSame('createEntity', $result->plan->operations[0]->op);
        self::assertSame('Producto', $result->plan->operations[0]->string('name'));
    }

    public function testInvalidJsonIsV1(): void
    {
        self::assertSame(['V1'], $this->codes('{no es json'));
    }

    public function testTopLevelMustBeAnObject(): void
    {
        self::assertSame(['V1'], $this->codes('[1, 2, 3]'));
    }

    public function testWrongVersionIsV1(): void
    {
        self::assertContains('V1', $this->codes($this->json(['version' => 2])));
    }

    public function testMissingSummaryIsV1(): void
    {
        self::assertContains('V1', $this->codes($this->json(['resumen' => ''])));
    }

    public function testUnknownOperationIsV2(): void
    {
        $json = $this->json(['operaciones' => [['id' => 'op1', 'op' => 'dropTable', 'motivo' => 'x', 'args' => []]]]);

        self::assertContains('V2', $this->codes($json));
    }

    public function testMissingRequiredArgumentIsV3(): void
    {
        $json = $this->json(['operaciones' => [['id' => 'op1', 'op' => 'createEntity', 'motivo' => 'x', 'args' => ['name' => 'Producto']]]]);

        self::assertContains('V3', $this->codes($json));
    }

    public function testUnknownArgumentIsV3(): void
    {
        $json = $this->json(['operaciones' => [['id' => 'op1', 'op' => 'createEntity', 'motivo' => 'x', 'args' => ['name' => 'Producto', 'table' => 'producto', 'sorpresa' => 'x']]]]);

        self::assertContains('V3', $this->codes($json));
    }

    public function testWrongArgumentTypeIsV3(): void
    {
        $json = $this->json(['operaciones' => [['id' => 'op1', 'op' => 'createEntity', 'motivo' => 'x', 'args' => ['name' => 'Producto', 'table' => 'producto', 'ownScope' => 'si']]]]);

        self::assertContains('V3', $this->codes($json));
    }

    public function testDuplicateIdIsV4(): void
    {
        $op = ['id' => 'op1', 'op' => 'createEntity', 'motivo' => 'x', 'args' => ['name' => 'Producto', 'table' => 'producto']];
        $json = $this->json(['operaciones' => [$op, $op]]);

        self::assertContains('V4', $this->codes($json));
    }

    public function testAnyIssueLeavesNoPlan(): void
    {
        $result = (new SetupPlanParser())->parse($this->json(['version' => 9]));

        self::assertNull($result->plan);
        self::assertFalse($result->isValid());
    }

    public function testModuleIsOptional(): void
    {
        $result = (new SetupPlanParser())->parse($this->json());

        self::assertNotNull($result->plan);
        self::assertNull($result->plan->module);
        self::assertArrayNotHasKey('modulo', $result->plan->toArray());
    }

    public function testModuleIsReadTrimmedWithADefaultIconAndSurvivesARoundTrip(): void
    {
        $result = (new SetupPlanParser())->parse($this->json(['modulo' => ['nombre' => '  Checklist EPP ']]));

        self::assertNotNull($result->plan);
        self::assertSame(['name' => 'Checklist EPP', 'icon' => 'folder'], $result->plan->module);

        $again = (new SetupPlanParser())->parse(json_encode($result->plan->toArray(), JSON_THROW_ON_ERROR));
        self::assertSame($result->plan->module, $again->plan?->module);
    }

    public function testMalformedModuleIsV1(): void
    {
        foreach ([
            'texto suelto' => 'Checklist',
            'lista' => ['Checklist'],
            'sin nombre' => ['icono' => 'folder'],
            'nombre vacío' => ['nombre' => '   '],
            'nombre muy largo' => ['nombre' => str_repeat('a', 61)],
            'clave desconocida' => ['nombre' => 'Checklist', 'color' => 'rojo'],
            'ícono inválido' => ['nombre' => 'Checklist', 'icono' => 'Mi Ícono'],
        ] as $label => $module) {
            self::assertSame(['V1'], $this->codes($this->json(['modulo' => $module])), $label);
        }
    }

    public function testAddEntityToModuleIsAnAllowedOperation(): void
    {
        $result = (new SetupPlanParser())->parse($this->json(['operaciones' => [
            ['id' => 'op1', 'op' => 'addEntityToModule', 'motivo' => 'Al menú', 'args' => ['entity' => 'Producto']],
        ]]));

        self::assertTrue($result->isValid());
    }
}
