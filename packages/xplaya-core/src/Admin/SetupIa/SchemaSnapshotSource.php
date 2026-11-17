<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/** De dónde sale la foto del esquema. Existe para poder probar al generador sin base de datos. */
interface SchemaSnapshotSource
{
    public function build(): SchemaSnapshot;
}
