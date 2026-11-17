<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * Una operación del plan, ya con la forma mínima verificada por
 * SetupPlanParser (id, nombre de operación conocido, motivo y args del tipo
 * correcto). Que sus valores tengan sentido contra el esquema es trabajo de
 * SetupPlanValidator.
 */
final class PlanOperation
{
    /** @param array<string, mixed> $args */
    public function __construct(
        public readonly string $id,
        public readonly string $op,
        public readonly string $motivo,
        public readonly array $args,
    ) {
    }

    public function string(string $key): string
    {
        $value = $this->args[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->args) && $this->args[$key] !== null;
    }

    /** @return array{id: string, op: string, motivo: string, args: object|array<string, mixed>} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'op' => $this->op, 'motivo' => $this->motivo, 'args' => $this->args === [] ? new \stdClass() : $this->args];
    }
}
