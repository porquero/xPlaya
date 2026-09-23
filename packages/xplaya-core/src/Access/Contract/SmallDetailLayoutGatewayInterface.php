<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lee y escribe xplaya_entity_small_detail_layout (B041, pedido de
 * Cristian: "Agrega otra configuración para layout/smallDetail. Esta es
 * la que se muestra en la vista de la entidad Padre en el modal para
 * crear o editar") - el árbol de filas/celdas del formulario COMPACTO que
 * se usa dentro del modal de crear/editar un hijo desde la vista de un
 * padre (EntityCreatePageController/EntityEditPageController cuando hay
 * parentContext), uno por entidad, independiente de xplaya_entity_layout
 * (ese es el layout de detalle/formulario COMPLETO) y de
 * xplaya_entity_definition, mismo criterio que LayoutGatewayInterface:
 * alcanza por igual a una entidad de código y a una creada por el
 * usuario.
 *
 * Lee y escribe el árbol siempre entero, nunca fila por fila - mismo
 * motivo que LayoutGatewayInterface.
 *
 * Vive en Access/Contract por el mismo motivo que LayoutGatewayInterface.
 * Schema\CompositeEntityMetaProvider lo lee una vez por request vía
 * findAll() para reemplazar Access\Meta\EntityMeta::$smallDetailLayout -
 * A DIFERENCIA de LayoutGatewayInterface (que reemplaza incondicionalmente,
 * incluso con un árbol vacío guardado - ver el docblock de esa interfaz),
 * acá CompositeEntityMetaProvider SÍ descarta un árbol vacío guardado
 * (mismo criterio "$columns !== []" que ya usa para
 * ListLayoutGatewayInterface), porque acá no existe ningún flujo de
 * "resetear a vacío a propósito" en la pantalla de edición - un árbol
 * vacío guardado solo puede significar "todavía no se guardó nada
 * explícito", así que cae en el mismo default que EntityMeta ya resuelve
 * sin fila en absoluto. Admin\SchemaSynchronizer::setSmallDetailLayout()
 * es el único escritor - esta interfaz no valida nada por sí misma (anchos
 * entre 1 y 12, nombres de campo conocidos, suma <= 12 por fila), eso es
 * trabajo suyo antes de llegar acá.
 */
interface SmallDetailLayoutGatewayInterface
{
    /**
     * @return array<string, array<int, array{cells: array<int, array{type: string, name?: string, width: int}>}>>
     *         Keyed por nombre de entidad - una sola consulta para todas
     *         las entidades con fila acá, nunca una por entidad.
     */
    public function findAll(): array;

    /**
     * Upsert del árbol completo de $entityName.
     *
     * @param array<int, array{cells: array<int, array{type: string, name?: string, width: int}>}> $rows
     */
    public function save(string $entityName, array $rows): void;
}
