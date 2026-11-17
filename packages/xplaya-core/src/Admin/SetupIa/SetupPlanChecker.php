<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * Revisa el texto de un plan de punta a punta, sin ejecutar nada: lo lee
 * (V1-V4) y, si se pudo leer, lo valida contra el esquema real de este
 * momento (V5-V15). Es lo que usan "Validar" y "Ejecutar" de la pantalla
 * Setup IA, para que ambos apliquen exactamente las mismas reglas.
 */
final class SetupPlanChecker
{
    public function __construct(
        private readonly SetupPlanParser $parser,
        private readonly SetupPlanValidator $validator,
        private readonly SchemaSnapshotBuilder $snapshots,
    ) {
    }

    public function check(string $json): PlanCheckResult
    {
        $parsed = $this->parser->parse($json);
        if ($parsed->plan === null) {
            return new PlanCheckResult(null, $parsed->issues);
        }

        return new PlanCheckResult($parsed->plan, $this->validator->validate($parsed->plan, $this->snapshots->build()));
    }
}
