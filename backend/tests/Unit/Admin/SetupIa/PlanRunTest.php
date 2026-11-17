<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin\SetupIa;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Admin\SetupIa\OperationResult;
use Xplaya\Core\Admin\SetupIa\PlanRun;
use Xplaya\Core\Admin\SetupIa\SetupPlan;
use Xplaya\Core\Admin\SetupIa\SetupPlanParser;

/**
 * El avance de un plan: qué toca ejecutar, qué se puede reanudar y qué no se
 * puede tocar una vez hecho. PHP puro.
 */
final class PlanRunTest extends TestCase
{
    /** @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $ops */
    private function plan(array $ops): SetupPlan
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
        self::assertNotNull($parsed->plan, 'el plan de prueba debe ser válido');

        return $parsed->plan;
    }

    private function threeOps(string $middleName = 'Bb'): SetupPlan
    {
        return $this->plan([
            ['op1', 'createEntity', ['name' => 'Aa', 'table' => 'aa']],
            ['op2', 'createEntity', ['name' => $middleName, 'table' => 'bb']],
            ['op3', 'createEntity', ['name' => 'Cc', 'table' => 'cc']],
        ]);
    }

    public function testStartsAtTheFirstOperationAndAllArePending(): void
    {
        $run = new PlanRun($this->threeOps());

        self::assertSame('op1', $run->next()?->id);
        self::assertSame('pendiente', $run->statusOf('op2'));
        self::assertFalse($run->isFinished());
        self::assertNull($run->failure());
    }

    public function testDoneOperationsAdvanceAndFinish(): void
    {
        $run = (new PlanRun($this->threeOps()))
            ->withResult(OperationResult::done('op1', 'ok'))
            ->withResult(OperationResult::done('op2', 'ok'));

        self::assertSame('op3', $run->next()?->id);
        self::assertSame(2, $run->doneCount());

        $run = $run->withResult(OperationResult::done('op3', 'ok'));
        self::assertTrue($run->isFinished());
        self::assertNull($run->next());
    }

    public function testFailureStopsAtThatOperationAndRetryReplacesIt(): void
    {
        $run = (new PlanRun($this->threeOps()))
            ->withResult(OperationResult::done('op1', 'ok'))
            ->withResult(OperationResult::failed('op2', 'se rompió'));

        self::assertSame('op2', $run->next()?->id);
        self::assertSame('fallida', $run->statusOf('op2'));
        self::assertSame('se rompió', $run->failure()?->message);
        self::assertSame('pendiente', $run->statusOf('op3'));

        $run = $run->withResult(OperationResult::done('op2', 'ahora sí'));
        self::assertNull($run->failure());
        self::assertSame('op3', $run->next()?->id);
    }

    public function testEditedPlanKeepsDoneOperationsAndDropsTheFailure(): void
    {
        $run = (new PlanRun($this->threeOps()))
            ->withResult(OperationResult::done('op1', 'ok'))
            ->withResult(OperationResult::failed('op2', 'se rompió'));

        $resumed = $run->withEditedPlan($this->threeOps('Bb2'));

        self::assertSame('hecha', $resumed->statusOf('op1'));
        self::assertSame('pendiente', $resumed->statusOf('op2'));
        self::assertSame('op2', $resumed->next()?->id);
        self::assertSame('Bb2', $resumed->next()?->string('name'));
    }

    public function testEditedPlanCannotChangeOrRemoveADoneOperation(): void
    {
        $run = (new PlanRun($this->threeOps()))->withResult(OperationResult::done('op1', 'ok'));

        $changed = $this->plan([
            ['op1', 'createEntity', ['name' => 'Otro', 'table' => 'aa']],
            ['op2', 'createEntity', ['name' => 'Bb', 'table' => 'bb']],
        ]);

        try {
            $run->withEditedPlan($changed);
            self::fail('debía rechazar el cambio de una operación hecha');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('op1', $e->getMessage());
        }

        $removed = $this->plan([['op2', 'createEntity', ['name' => 'Bb', 'table' => 'bb']]]);
        try {
            $run->withEditedPlan($removed);
            self::fail('debía rechazar quitar una operación hecha');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('op1', $e->getMessage());
        }
    }

    public function testReorderingKeysOfADoneOperationIsNotAChange(): void
    {
        $run = (new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Aa', 'table' => 'aa']],
        ])))->withResult(OperationResult::done('op1', 'ok'));

        $reordered = $this->plan([
            ['op1', 'createEntity', ['table' => 'aa', 'name' => 'Aa']],
            ['op2', 'createEntity', ['name' => 'Bb', 'table' => 'bb']],
        ]);

        self::assertSame('op2', $run->withEditedPlan($reordered)->next()?->id);
    }

    public function testRoundTripThroughArrayKeepsPlanAndResults(): void
    {
        $run = (new PlanRun($this->threeOps()))
            ->withResult(OperationResult::done('op1', 'ok'))
            ->withResult(OperationResult::failed('op2', 'se rompió'));

        $copy = PlanRun::fromArray(json_decode(json_encode($run->toArray(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR));

        self::assertSame('hecha', $copy->statusOf('op1'));
        self::assertSame('fallida', $copy->statusOf('op2'));
        self::assertSame('op2', $copy->next()?->id);
        self::assertSame('Cc', $copy->plan->operations[2]->string('name'));
    }

    public function testEditedPlanCannotRenameTheModuleOnceAnEntityWasPlacedInIt(): void
    {
        $build = static function (string $module): SetupPlan {
            $parsed = (new SetupPlanParser())->parse(json_encode([
                'version' => 1, 'resumen' => 'x', 'supuestos' => [], 'noSoportado' => [],
                'modulo' => ['nombre' => $module],
                'operaciones' => [
                    ['id' => 'op1', 'op' => 'createEntity', 'motivo' => 'x', 'args' => ['name' => 'Aa', 'table' => 'aa']],
                    ['id' => 'op2', 'op' => 'addEntityToModule', 'motivo' => 'x', 'args' => ['entity' => 'Aa']],
                    ['id' => 'op3', 'op' => 'createEntity', 'motivo' => 'x', 'args' => ['name' => 'Bb', 'table' => 'bb']],
                ],
            ], JSON_THROW_ON_ERROR));
            self::assertNotNull($parsed->plan);

            return $parsed->plan;
        };

        $run = (new PlanRun($build('Uno')))
            ->withResult(OperationResult::done('op1', 'ok'))
            ->withResult(OperationResult::done('op2', 'ok'));

        // Mientras no haya una entidad ya colocada, el nombre sí se puede cambiar.
        $early = (new PlanRun($build('Uno')))->withResult(OperationResult::done('op1', 'ok'));
        self::assertSame('Dos', $early->withEditedPlan($build('Dos'))->plan->module['name'] ?? null);

        $this->expectException(\InvalidArgumentException::class);
        $run->withEditedPlan($build('Dos'));
    }
}
