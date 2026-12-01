<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

/**
 * Resultado de evaluar las dependencias de una entidad contra un registro:
 * qué campos quedan ocultos y cuáles son obligatorios por dependencia.
 */
final class DependencyState
{
    /**
     * @param array<string, true> $hidden Nombres lógicos de campos ocultos
     * @param array<string, true> $required Nombres lógicos de campos obligatorios por dependencia (nunca uno oculto)
     * @param array<string, true> $readOnly Nombres lógicos de campos de solo lectura por dependencia (nunca uno oculto)
     */
    public function __construct(
        public readonly array $hidden = [],
        public readonly array $required = [],
        public readonly array $readOnly = [],
    ) {
    }

    public function isReadOnly(string $field): bool
    {
        return isset($this->readOnly[$field]);
    }

    public function isHidden(string $field): bool
    {
        return isset($this->hidden[$field]);
    }

    public function isRequired(string $field): bool
    {
        return isset($this->required[$field]);
    }

    /** @return array<int, string> */
    public function hiddenNames(): array
    {
        return array_keys($this->hidden);
    }
}
