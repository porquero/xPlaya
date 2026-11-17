<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * Resultado de SetupPlanParser::parse(): o hay un plan (y entonces `issues`
 * está vacío), o no lo hay y `issues` explica por qué. Nunca un plan a
 * medias: con un solo problema de forma, SetupPlanValidator no corre las
 * reglas contra el esquema, porque validar una operación que falta o que
 * está mal armada produciría errores en cascada engañosos.
 */
final class PlanParseResult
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
