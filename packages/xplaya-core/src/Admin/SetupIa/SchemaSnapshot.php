<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * La "foto" del esquema que se le entrega a la IA y que el validador usa
 * como punto de partida: solo estructura (entidades, campos, valores de
 * Lista, relaciones, fórmula), jamás registros ni campos internos.
 *
 * Forma de cada entidad:
 *   name, label, table (sin prefijo), codeDefined, customizable, ownScope,
 *   teamScope, formula (?string),
 *   fields:    [{name, column, type, format?, nullable, required, readOnly,
 *                enumValues: [{value, label}], enumSource?}],
 *   relations: [{name, type, target, viaTable?}]
 *
 * Más `reservedTables`: nombres de tabla (sin prefijo) que ya existen en la
 * base aunque no sean entidades de negocio (etiquetas, menú, permisos...) y
 * que un plan no puede reutilizar.
 *
 * Es un valor inmutable; SetupPlanValidator trabaja sobre una copia en
 * arreglos y nunca modifica esta clase.
 */
final class SchemaSnapshot
{
    /** @param array<string, array<string, mixed>> $entitiesByName */
    private function __construct(
        private readonly array $entitiesByName,
        public readonly bool $baseCurrencyConfigured,
        /** @var array<int, string> */
        public readonly array $reservedTables,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $entities
     * @param array<int, string> $reservedTables
     */
    public static function fromEntities(array $entities, bool $baseCurrencyConfigured = false, array $reservedTables = []): self
    {
        $byName = [];
        foreach ($entities as $entity) {
            $byName[(string) $entity['name']] = $entity;
        }
        ksort($byName);

        $reservedTables = array_values(array_unique($reservedTables));
        sort($reservedTables);

        return new self($byName, $baseCurrencyConfigured, $reservedTables);
    }

    /** @return array<string, array<string, mixed>> */
    public function entities(): array
    {
        return $this->entitiesByName;
    }

    public function has(string $entityName): bool
    {
        return isset($this->entitiesByName[$entityName]);
    }

    /** @return array{baseCurrencyConfigured: bool, reservedTables: array<int, string>, entities: array<int, array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'baseCurrencyConfigured' => $this->baseCurrencyConfigured,
            'reservedTables' => $this->reservedTables,
            'entities' => array_values($this->entitiesByName),
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}
