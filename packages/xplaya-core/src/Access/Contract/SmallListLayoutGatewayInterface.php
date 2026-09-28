<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lee y escribe xplaya_entity_small_list_layout (B041, pedido de
 * Cristian: "Agrega otra configuración para layout/smallList. Esta es la
 * que se muestra en la vista de la entidad Padre") - que campos muestra
 * la tabla COMPACTA de una entidad cuando aparece como hijo en el panel de
 * registros relacionados de un padre (EntityDetailPageController::
 * relatedSections()), uno por entidad, independiente de
 * xplaya_entity_list_layout (ese es el layout de la VISTA LISTA propia de
 * la entidad, /entities/{tipo}) y de xplaya_entity_definition, mismo
 * criterio que ListLayoutGatewayInterface: alcanza por igual a una
 * entidad de código y a una creada por el usuario.
 *
 * Lee y escribe el array siempre entero, nunca campo por campo - mismo
 * motivo que ListLayoutGatewayInterface (JSON chico, una sola pantalla de
 * edición).
 *
 * Vive en Access/Contract por el mismo motivo que ListLayoutGatewayInterface:
 * Security e Infrastructure no pueden depender entre sí bajo deptrac.yaml.
 * Schema\CompositeEntityMetaProvider lo lee una vez por request vía
 * findAll() para reemplazar Access\Meta\EntityMeta::$smallListFields,
 * dejando tal cual el default (Layout::$smallListFields si la *Definition
 * de código lo declaró, o EntityMeta::DEFAULT_SMALL_FIELDS filtrado contra
 * los campos reales) para toda entidad sin fila guardada acá;
 * Admin\SchemaSynchronizer::setSmallListColumns() es el único escritor -
 * esta interfaz no valida nada por sí misma (nombres de campo conocidos,
 * sin duplicados), eso es trabajo suyo antes de llegar acá.
 *
 * Mismas dos formas de elemento que ListLayoutGatewayInterface (`string` o
 * `array{field: string, width?: ?string}`, pedido de Cristian: ancho
 * explícito por columna en % o px, estilo EspoCRM) - ver el docblock de esa
 * interfaz y de Access\Meta\Layout::$smallListColumnWidths.
 */
interface SmallListLayoutGatewayInterface
{
    /**
     * @return array<string, array{columns: array<int, string|array{field: string, width?: ?string}>, showCreateButton: ?bool, showAttachButton: ?bool}> Keyed por
     *         nombre de entidad - una sola consulta para todas las
     *         entidades con fila acá, nunca una por entidad. showCreateButton/
     *         showAttachButton (B048) son el default global de layout/
     *         small-list para esta entidad como hijo - ver
     *         Access\Meta\Layout::$smallListShowCreateButton.
     */
    public function findAll(): array;

    /**
     * Upsert del array completo de columnas de $entityName, más (B048) sus
     * dos flags globales de layout/small-list. null en $showCreateButton/
     * $showAttachButton guarda "sin definir" (equivale a mostrado, ver
     * Access\Meta\Layout::$smallListShowCreateButton) - a diferencia de
     * $columns, un array vacío no tiene acá ningún significado especial
     * propio: ambos flags se guardan tal cual vienen, siempre.
     *
     * @param array<int, string|array{field: string, width?: ?string}> $columns
     */
    public function save(string $entityName, array $columns, ?bool $showCreateButton = null, ?bool $showAttachButton = null): void;
}
