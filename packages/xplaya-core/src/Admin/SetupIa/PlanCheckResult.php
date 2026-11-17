<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/** Resultado de revisar el texto de un plan: el plan (si se pudo leer) y todos los problemas encontrados. */
final class PlanCheckResult
{
    /** @param array<int, PlanIssue> $issues */
    public function __construct(
        public readonly ?SetupPlan $plan,
        public readonly array $issues,
    ) {
    }

    public function isValid(): bool
    {
        return $this->plan !== null && $this->issues === [];
    }
}
