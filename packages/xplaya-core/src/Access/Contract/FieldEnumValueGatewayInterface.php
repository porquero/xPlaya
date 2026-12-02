<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lee y escribe `xplaya_field_enum_value` - el catálogo de valores de un
 * campo `FieldType::Enum` administrado (B007), independiente de
 * `xplaya_entity_definition` a propósito, mismo criterio que
 * `EntityFormulaGatewayInterface`/`LayoutGatewayInterface`: es una tabla
 * chica de la que `Schema\DbEntityMetaProvider` depende para construir
 * `EntityMeta`, y `EntityMeta` es de lo que depende `DataAccess` - no puede
 * pasar por `DataAccess` tampoco.
 *
 * Sin CHECK ni FK a `field_definition` (regla 8) - la integridad
 * ("este valor pertenece a este campo, este campo es de verdad Enum") es
 * responsabilidad de `Admin\SchemaSynchronizer`, no de la base.
 *
 * `value` es inmutable una vez creado (ver FieldEnumOption) - esta interfaz
 * no ofrece ningún método para cambiarlo, solo para agregar, borrar
 * (lógico) o corregir la etiqueta.
 */
interface FieldEnumValueGatewayInterface
{
    /**
     * Catálogo activo de TODOS los campos Enum administrados, de una sola
     * consulta (join contra `field_definition`) - nunca una por entidad ni
     * una por campo. `Schema\DbEntityMetaProvider` la llama una sola vez
     * por request y la parte por `entityDefinitionId`/`logicalName` para
     * poblar `FieldDefinition::$enumOptions` de cada campo Enum que
     * encuentre, mismo espíritu que `LayoutGatewayInterface::findAll()`.
     *
     * @return array<string, array<string, array<int, array{value: string, label: string, color: ?string}>>>
     *         entityDefinitionId => logicalName => valores, en el orden de
     *         `sort_order` (el orden en que se agregaron - no hay
     *         reordenado todavía).
     */
    public function findAllActive(): array;

    /**
     * El catálogo de UN campo puntual, con el id de cada valor - lo que
     * necesita la pantalla "Valores" para poder editar la etiqueta o
     * borrar una fila puntual (Admin\SchemaSynchronizer no expone el id a
     * ningún otro consumidor).
     *
     * @return array<int, array{id: string, value: string, label: string, color: ?string}>
     */
    public function valuesForField(string $fieldDefinitionId): array;

    /** Si ya existe un valor ACTIVO igual (comparación exacta, sensible a mayúsculas) para este campo. */
    public function valueExistsForField(string $fieldDefinitionId, string $value): bool;

    public function insertValue(string $id, string $fieldDefinitionId, string $value, string $label, int $sortOrder, ?string $color = null): void;

    /** Color '#RRGGBB' del valor, o null para quitarlo. */
    public function updateValueColor(string $id, ?string $color): void;

    /** Nunca cambia `value` - ver el docblock de la clase. */
    public function updateValueLabel(string $id, string $label): void;

    /** Borrado lógico (regla 9) - una fila que ya guardó este valor lo conserva tal cual, crudo, sin resolver a ninguna etiqueta. */
    public function deleteValue(string $id): void;
}
