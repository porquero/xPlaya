<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * Lo que devuelve el generador: el texto del plan para el editor y los
 * problemas que aún tiene. Un plan con problemas se entrega igual (el
 * usuario puede corregirlo a mano); `$plan` es null solo si lo recibido ni
 * siquiera se pudo leer como plan.
 */
final class PlanGenerationResult
{
    /** @param array<int, PlanIssue> $issues */
    public function __construct(
        public readonly string $planText,
        public readonly ?SetupPlan $plan,
        public readonly array $issues,
        public readonly int $attempts,
    ) {
    }

    public function isValid(): bool
    {
        return $this->plan !== null && $this->issues === [];
    }
}
