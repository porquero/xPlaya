<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * El avance de un plan: el plan mismo más el resultado de cada operación ya
 * intentada. Es un valor inmutable y serializable (toArray/fromArray), para
 * que la pantalla lo guarde en la sesión entre una operación y la siguiente.
 *
 * Reglas:
 *  - Las operaciones se ejecutan en orden y la ejecución se detiene en la
 *    primera que falla; por eso las "hechas" siempre son un prefijo del plan.
 *  - Una operación sin resultado está pendiente.
 *  - Reanudar es volver a pedir next(): devuelve la fallida (se reintenta) o
 *    la primera pendiente. Las hechas nunca se repiten.
 */
final class PlanRun
{
    /** @var array<string, OperationResult> */
    private array $results = [];

    /** @param array<int, OperationResult> $results */
    public function __construct(public readonly SetupPlan $plan, array $results = [])
    {
        foreach ($results as $result) {
            $this->results[$result->operationId] = $result;
        }
    }

    /** La primera operación que no está hecha, o null si el plan terminó. */
    public function next(): ?PlanOperation
    {
        foreach ($this->plan->operations as $op) {
            if (($this->results[$op->id] ?? null)?->isDone() !== true) {
                return $op;
            }
        }

        return null;
    }

    public function isFinished(): bool
    {
        return $this->next() === null;
    }

    /** La operación detenida por un fallo, si la ejecución quedó en una. */
    public function failure(): ?OperationResult
    {
        $next = $this->next();

        $result = $next === null ? null : ($this->results[$next->id] ?? null);

        return $result !== null && $result->status === OperationResult::FAILED ? $result : null;
    }

    public function statusOf(string $operationId): string
    {
        return ($this->results[$operationId] ?? null)?->status ?? OperationResult::PENDING;
    }

    public function resultOf(string $operationId): ?OperationResult
    {
        return $this->results[$operationId] ?? null;
    }

    public function doneCount(): int
    {
        return count(array_filter($this->results, static fn (OperationResult $r): bool => $r->isDone()));
    }

    public function withResult(OperationResult $result): self
    {
        $results = $this->results;
        $results[$result->operationId] = $result;

        return new self($this->plan, array_values($results));
    }

    /**
     * El usuario corrigió el plan después de un fallo y quiere reanudar. Las
     * operaciones ya hechas no se pueden cambiar ni quitar (sus efectos están
     * en la base); todo lo demás sí. Se descarta el resultado de la fallida.
     *
     * @throws \InvalidArgumentException si el plan editado altera una operación ya hecha
     */
    public function withEditedPlan(SetupPlan $edited): self
    {
        $kept = [];
        $index = 0;
        $modulePlaced = false;
        foreach ($this->plan->operations as $op) {
            $result = $this->results[$op->id] ?? null;
            if ($result === null || !$result->isDone()) {
                break;
            }

            $same = $edited->operations[$index] ?? null;
            if ($same === null || self::fingerprint($same) !== self::fingerprint($op)) {
                throw new \InvalidArgumentException(sprintf(
                    'La operación "%s" ya se ejecutó y no se puede cambiar ni quitar: sus efectos ya están en el sistema. Deja las operaciones hechas tal cual y edita solo desde la primera que falta.',
                    $op->id,
                ));
            }

            $modulePlaced = $modulePlaced || $op->op === 'addEntityToModule';
            $kept[] = $result;
            ++$index;
        }

        // Con una entidad ya en el menú del módulo, cambiar su nombre o ícono dejaría
        // el resto del plan en un grupo distinto: se bloquea igual que una operación hecha.
        if ($modulePlaced && $edited->module !== $this->plan->module) {
            throw new \InvalidArgumentException('El módulo del menú ya se usó en operaciones hechas y no se puede cambiar. Deja "modulo" tal cual.');
        }

        return new self($edited, $kept);
    }

    /** @return array{plan: array<string, mixed>, results: array<int, array<string, string>>} */
    public function toArray(): array
    {
        return [
            'plan' => $this->plan->toArray(),
            'results' => array_values(array_map(static fn (OperationResult $r): array => $r->toArray(), $this->results)),
        ];
    }

    /**
     * @param array<string, mixed> $data lo que devolvió toArray()
     * @throws \InvalidArgumentException si el plan guardado ya no se puede leer
     */
    public static function fromArray(array $data): self
    {
        $parsed = (new SetupPlanParser())->parse(json_encode($data['plan'] ?? null, JSON_THROW_ON_ERROR));
        if ($parsed->plan === null) {
            throw new \InvalidArgumentException('El plan guardado no se pudo leer.');
        }

        $results = [];
        foreach ($data['results'] ?? [] as $raw) {
            if (is_array($raw)) {
                $results[] = OperationResult::fromArray($raw);
            }
        }

        return new self($parsed->plan, $results);
    }

    private static function fingerprint(PlanOperation $op): string
    {
        return json_encode([$op->id, $op->op, self::normalized($op->args)], JSON_THROW_ON_ERROR);
    }

    /** Ordena las claves de los objetos para que reordenar el JSON no cuente como un cambio. */
    private static function normalized(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $value = array_map(self::normalized(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
