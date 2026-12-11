<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Una regla de dependencia entre dos campos de la misma entidad: el campo
 * afectado cambia de comportamiento (se muestra, o es obligatorio) solo
 * cuando el campo de referencia cumple la condición.
 *
 * No es un control de acceso: ocultar un campo por dependencia no lo saca
 * de FieldSecurity. Es una regla de forma del dato, igual que "Requerido".
 *
 * @api
 */
final class FieldDependency
{
    /**
     * Referencia especial en lugar de un campo: si el registro es nuevo (se
     * está creando) o ya se guardó. Permite ocultar, bloquear o exigir algo
     * solo en el alta, o solo después de guardar por primera vez.
     */
    public const RECORD_STATE = '@record';
    public const STATE_NEW = 'new';
    public const STATE_SAVED = 'saved';

    /**
     * @param string $targetField Nombre lógico del campo afectado
     * @param string $controllerField Nombre lógico del campo de referencia
     * @param array<int, string> $values Valores de la condición, siempre como
     *        texto (un Sí/No se guarda como '1'/'0'); vacío para empty/notEmpty
     */
    public function __construct(
        public readonly string $targetField,
        public readonly DependencyEffect $effect,
        public readonly string $controllerField,
        public readonly DependencyOperator $operator,
        public readonly array $values = [],
    ) {
    }

    /**
     * @param array{targetField: string, effect: string, controllerField: string, operator: string, values?: array<int, string>} $row
     */
    public static function fromStoredArray(array $row): self
    {
        return new self(
            $row['targetField'],
            DependencyEffect::from($row['effect']),
            $row['controllerField'],
            DependencyOperator::from($row['operator']),
            array_values(array_map('strval', $row['values'] ?? [])),
        );
    }

    /** @return array{targetField: string, effect: string, controllerField: string, operator: string, values: array<int, string>} */
    public function toStoredArray(): array
    {
        return [
            'targetField' => $this->targetField,
            'effect' => $this->effect->value,
            'controllerField' => $this->controllerField,
            'operator' => $this->operator->value,
            'values' => $this->values,
        ];
    }
}
