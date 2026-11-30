<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Qué le pasa a un campo cuando se cumple la condición de una dependencia.
 * Quedan preparados para sumar efectos nuevos (solo lectura, por ejemplo)
 * sin tocar la tabla.
 */
enum DependencyEffect: string
{
    /** El campo solo se muestra (y solo se guarda) cuando se cumple la condición. */
    case Visible = 'visible';

    /** El campo exige un valor cuando se cumple la condición. */
    case Required = 'required';
}
