<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lee y escribe xplaya_relation_button_layout (B048, pedido de Cristian:
 * "los botones ... son opcionales según contexto del proceso y relación
 * padre-hijo") - a diferencia de SmallListLayoutGatewayInterface (un
 * default GLOBAL por entidad HIJA, layout/small-list), esta tabla guarda
 * una excepción puntual por cada par (entidad PADRE, relación) - "un
 * apartado aparte de la entidad" que Cristian pidió, inspirado en el
 * Layout Manager de EspoCRM. Deliberadamente sin llave foránea hacia
 * xplaya_relation_definition (instrucción 8, y el mismo motivo que
 * SmallListLayoutGatewayInterface no la tiene hacia xplaya_entity_definition):
 * esa tabla solo tiene fila para una relación creada desde el Entity
 * Manager (RelationDefinition::$isManaged), así que una FK dejaría afuera
 * toda relación declarada en código (Account.contacts, etc.) - esta
 * necesita alcanzar a las dos por igual.
 *
 * Clave compuesta (parentEntity, relationName) porque $relation->name solo
 * es único DENTRO de las relaciones de un mismo padre (dos entidades
 * distintas pueden declarar una relación con el mismo nombre lógico sin
 * relación entre sí).
 *
 * null en showCreateButton/showAttachButton es "heredar" - a propósito,
 * nunca se persiste como false: Admin\SchemaSynchronizer::
 * setRelationButtonLayout() borra la fila entera de una relación en vez de
 * guardar (null, null), para no acumular filas que no cambian nada
 * respecto al default de la entidad hija (ver PdoRelationButtonLayoutGateway::
 * saveAll()).
 *
 * Vive en Access/Contract por el mismo motivo que SmallListLayoutGatewayInterface:
 * Security e Infrastructure no pueden depender entre sí bajo deptrac.yaml.
 * Schema\CompositeEntityMetaProvider lo lee una vez por request vía
 * findAll() para completar Access\Meta\RelationDefinition::$showCreateButton/
 * $showAttachButton de cada relación de cada entidad - el motor solo ve
 * EntityMeta (instrucción 10), nunca esta tabla directamente.
 */
interface RelationButtonLayoutGatewayInterface
{
    /**
     * @return array<string, array<string, array{showCreateButton: ?bool, showAttachButton: ?bool, visible: bool, position: ?int, gridEdit: bool}>>
     *         Nombre de entidad PADRE => nombre de relación => flags - una
     *         sola consulta para todo el motor, nunca una por entidad ni
     *         por relación.
     */
    public function findAll(): array;

    /**
     * Reemplaza TODAS las excepciones de $parentEntity de un solo golpe -
     * la pantalla "layout/relations" (B048) tiene un único botón "Guardar"
     * para todas las relaciones de esa entidad a la vez, mismo criterio que
     * Admin\SchemaSynchronizer::saveEnumValues() (B046).
     *
     * @param array<string, array{showCreateButton: ?bool, showAttachButton: ?bool, visible?: bool, position?: ?int, gridEdit?: bool}> $settingsByRelationName
     *        Nombre de relación => flags (más visibilidad y posición del panel), para CADA relación elegible de
     *        $parentEntity (Admin\SchemaSynchronizer::setRelationButtonLayout()
     *        ya valida que ninguna falte y que ninguna sobre antes de
     *        llegar acá).
     */
    public function saveAll(string $parentEntity, array $settingsByRelationName): void;
}
