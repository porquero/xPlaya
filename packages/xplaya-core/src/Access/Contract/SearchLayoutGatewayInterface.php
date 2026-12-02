<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lee y escribe xplaya_entity_search_layout - qué campos recorre el cuadro
 * de búsqueda del listado de una entidad, uno por entidad. Tabla propia,
 * independiente de xplaya_entity_definition a propósito (mismo criterio que
 * ListLayoutGatewayInterface): alcanza por igual a una entidad de código y
 * a una creada por el administrador.
 *
 * Lee y escribe el array siempre entero. Esta interfaz no valida nada
 * (campos conocidos, sin repetidos): eso es trabajo de
 * Admin\SchemaSynchronizer::setSearchFields(), el único escritor.
 */
interface SearchLayoutGatewayInterface
{
    /**
     * @return array<string, array<int, string>> Keyed por nombre de entidad,
     *         una sola consulta para todas.
     */
    public function findAll(): array;

    /**
     * Upsert de la lista completa de campos de búsqueda de $entityName.
     *
     * @param array<int, string> $fields
     */
    public function save(string $entityName, array $fields): void;
}
