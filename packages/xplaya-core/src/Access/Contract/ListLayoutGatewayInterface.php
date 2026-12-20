<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lee y escribe xplaya_entity_list_layout - que campos muestra la vista
 * LISTA de una entidad y en que orden, uno por entidad, independiente de
 * xplaya_entity_layout (ese es el layout de DETALLE/formulario, un grid de
 * filas/celdas con ancho; esto es apenas un array ordenado de nombres de
 * campo) e independiente de xplaya_entity_definition a proposito, mismo
 * criterio que LayoutGatewayInterface/EntityFormulaGatewayInterface:
 * alcanza por igual a una entidad de codigo (Account, Contact, Task...) y
 * a una creada por el usuario, sin exigirle a la primera una fila en una
 * tabla que hoy es solo de Fase 2.
 *
 * Lee y escribe el array siempre entero, nunca campo por campo - es un
 * JSON chico, pensado para una sola pantalla de edicion, no para
 * consultarlo por fragmentos.
 *
 * Vive en Access/Contract por el mismo motivo que LayoutGatewayInterface:
 * Security e Infrastructure no pueden depender entre si bajo deptrac.yaml,
 * asi que un contrato que ambos lados necesitan vive una capa mas arriba.
 * Schema\CompositeEntityMetaProvider lo lee una vez por request vía
 * findAll() para reemplazar Access\Meta\Layout::$listFields, dejando tal
 * cual el que ya trae cada EntityMeta (el que armo su *Definition de
 * codigo, o el conjunto fijo que Schema\DbEntityMetaProvider arma para una
 * entidad del Entity Manager) para toda entidad sin fila guardada aca;
 * Admin\SchemaSynchronizer::setListColumns() es el unico escritor - esta
 * interfaz no valida nada por si misma (nombres de campo conocidos, sin
 * duplicados), eso es trabajo suyo antes de llegar aca.
 *
 * Cada elemento del array de columnas es `string` (nombre de campo, formato
 * original) o `array{field: string, width?: ?string}` (pedido de Cristian,
 * con capturas: ancho explícito por columna en % o px, estilo EspoCRM - ver
 * Access\Meta\Layout::$listColumnWidths) - esta interfaz no distingue entre
 * las dos formas, solo decodifica/codifica JSON tal cual; quien sí las
 * distingue es Schema\CompositeEntityMetaProvider::splitColumnsAndWidths(),
 * a propósito para que una fila guardada ANTES de este cambio (puro array
 * de strings) siga funcionando sin ninguna migración de datos.
 */
interface ListLayoutGatewayInterface
{
    /**
     * @return array<string, array<int, string|array{field: string, width?: ?string, noCurrency?: bool, link?: bool}>> Keyed por nombre de
     *         entidad - una sola consulta para todas las entidades con
     *         fila aca, nunca una por entidad (mismo motivo que
     *         LayoutGatewayInterface::findAll()).
     */
    public function findAll(): array;

    /**
     * Upsert del array completo de columnas de $entityName.
     *
     * @param array<int, string|array{field: string, width?: ?string, noCurrency?: bool, link?: bool}> $columns
     */
    public function save(string $entityName, array $columns): void;
}
