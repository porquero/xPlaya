<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * Un problema encontrado al validar un plan de Setup IA. `$operationId` es
 * null cuando el problema es del plan completo (JSON mal formado, demasiadas
 * operaciones) y no de una operación puntual; `$code` es la regla del
 * contrato que se incumplió ("V5", "V8", ...), para que la pantalla pueda
 * agrupar o resaltar sin interpretar el texto.
 */
final class PlanIssue
{
    public function __construct(
        public readonly ?string $operationId,
        public readonly string $code,
        public readonly string $message,
    ) {
    }

    /** @return array{operationId: ?string, code: string, message: string} */
    public function toArray(): array
    {
        return ['operationId' => $this->operationId, 'code' => $this->code, 'message' => $this->message];
    }
}
