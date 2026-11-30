<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lee y escribe xplaya_field_dependency: las reglas "este campo solo se
 * muestra / es obligatorio cuando aquel campo tiene tal valor". Independiente
 * de xplaya_entity_definition, igual que fórmulas y layouts: alcanza por
 * igual a una entidad de código y a una creada por el usuario.
 *
 * Las reglas de una entidad se leen y reemplazan siempre enteras, nunca una
 * por una. Esta interfaz no valida nada (campos conocidos, valores dentro del
 * conjunto del campo de referencia, ciclos): eso es trabajo de
 * Admin\SchemaSynchronizer::setFieldDependencies() antes de llegar acá.
 */
interface FieldDependencyGatewayInterface
{
    /**
     * @return array<string, array<int, array{targetField: string, effect: string, controllerField: string, operator: string, values: array<int, string>}>>
     *         Por nombre de entidad - una sola consulta para todas.
     */
    public function findAll(): array;

    /**
     * Reemplaza todas las reglas de $entityName (borrado lógico de las
     * anteriores). $rules vacío deja la entidad sin dependencias.
     *
     * @param array<int, array{targetField: string, effect: string, controllerField: string, operator: string, values: array<int, string>}> $rules
     */
    public function replaceForEntity(string $entityName, array $rules): void;
}
