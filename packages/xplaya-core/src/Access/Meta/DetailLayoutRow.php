<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Una fila de DetailLayout: sus celdas, en orden. Sin cantidad fija de
 * celdas ni de columnas - lo único que importa es que sus anchos (en
 * doceavos) sumen como máximo 12; quien escribe (Admin\SchemaSynchronizer::
 * setDetailLayout()) es quien lo exige, esta clase no valida nada por sí
 * misma.
 *
 * @api
 */
final class DetailLayoutRow
{
    /** @param array<int, DetailLayoutCell> $cells */
    public function __construct(
        public readonly array $cells,
    ) {
    }
}
