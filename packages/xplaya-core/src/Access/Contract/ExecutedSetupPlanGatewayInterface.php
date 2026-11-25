<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Historial de los planes del Setup IA que terminaron de ejecutarse. Solo se
 * guarda lo necesario para listarlos: el nombre del módulo, el resumen, la
 * fecha y el plan tal como se ejecutó. Nunca se edita ni se borra desde la
 * interfaz.
 */
interface ExecutedSetupPlanGatewayInterface
{
    public function record(?string $moduleName, string $summary, string $planJson): void;

    /**
     * Del más reciente al más antiguo.
     *
     * @return array<int, array{id: string, moduleName: ?string, summary: string, planJson: string, executedAt: string}>
     */
    public function findAll(): array;
}
