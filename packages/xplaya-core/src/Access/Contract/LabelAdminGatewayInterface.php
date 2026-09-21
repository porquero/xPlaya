<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Puerto de ESCRITURA sobre xplaya_label - separado de
 * LabelGatewayInterface (lectura, per-request, cacheado) a proposito,
 * mismo patron que DefaultRolePermissionGatewayInterface separado del
 * lado de lectura de permisos: quien solo necesita resolver etiquetas
 * (LabelResolver, y con el los varios fakes de test que implementan
 * LabelGatewayInterface) no se entera de que esta interfaz existe, y no
 * hace falta tocarlos cuando esta cambia.
 *
 * Un solo metodo porque un solo caso de uso lo necesita hoy:
 * SchemaSynchronizer::setLabel() (creacion de entidad/campo con "Nombre",
 * y edicion posterior desde /admin/schema/.../fields/{field}/edit).
 */
interface LabelAdminGatewayInterface
{
    /**
     * Crea la fila si no existe, o la actualiza (revive si estaba
     * soft-deleted) si ya existe - `uq_label_key_locale` no incluye
     * `deleted` en su UNIQUE KEY (database/schema.sql seccion 8), asi que
     * un INSERT liso chocaria contra una fila soft-deleted con la misma
     * clave+locale en vez de revivirla. Mismo patron que
     * RolePermissionAdminGateway::setEntityPermission() (`INSERT ...
     * ON DUPLICATE KEY UPDATE`).
     */
    public function upsert(string $id, string $labelKey, string $locale, string $label): void;
}
