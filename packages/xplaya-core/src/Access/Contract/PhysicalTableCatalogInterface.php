<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Qué tablas existen de verdad en la base. Es lo único que el catálogo de
 * entidades (EntityMetaProviderInterface) no sabe: las tablas propias del
 * sistema (etiquetas, menú, permisos...) no son entidades, pero un nombre de
 * tabla nuevo no puede chocar con ellas. Solo lectura.
 */
interface PhysicalTableCatalogInterface
{
    /** @return array<int, string> Nombres físicos, con prefijo, tal como están en la base. */
    public function physicalTableNames(): array;
}
