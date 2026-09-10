<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lee y escribe xplaya_entity_layout - el árbol de filas/celdas de
 * detalle/formulario, uno por entidad, independiente de
 * xplaya_entity_definition a propósito (mismo criterio que
 * EntityFormulaGatewayInterface): alcanza por igual a una entidad de
 * código (Account, Contact, Task...) y a una creada por el usuario, sin
 * exigirle a la primera una fila en una tabla que hoy es solo de Fase 2.
 *
 * Lee y escribe el árbol siempre entero, nunca fila por fila - es un JSON
 * chico, pensado para una sola pantalla de edición, no para consultarlo
 * por fragmentos.
 *
 * Vive en Access/Contract por el mismo motivo que
 * EntityFormulaGatewayInterface: Security e Infrastructure no pueden
 * depender entre sí bajo deptrac.yaml, así que un contrato que ambos lados
 * necesitan vive una capa más arriba. Schema\CompositeEntityMetaProvider lo
 * lee una vez por request vía findAll() para poblar
 * EntityMeta::$detailLayout, con el fallback trivial
 * (Access\Meta\DetailLayout::fallbackFrom()) para toda entidad sin fila
 * guardada; Admin\SchemaSynchronizer::setDetailLayout() es el único
 * escritor - esta interfaz no valida nada por sí misma (nombres de campo
 * conocidos, anchos entre 1 y 12, suma <= 12 por fila), eso es trabajo
 * suyo antes de llegar acá.
 */
interface LayoutGatewayInterface
{
    /**
     * @return array<string, array<int, array{cells: array<int, array{type: string, name?: string, width: int}>}>>
     *         Keyed por nombre de entidad - una sola consulta para todas
     *         las entidades con fila acá, nunca una por entidad (mismo
     *         motivo que EntityFormulaGatewayInterface::findAll()).
     */
    public function findAll(): array;

    /**
     * Upsert del árbol completo de $entityName.
     *
     * @param array<int, array{cells: array<int, array{type: string, name?: string, width: int}>}> $rows
     */
    public function save(string $entityName, array $rows): void;
}
