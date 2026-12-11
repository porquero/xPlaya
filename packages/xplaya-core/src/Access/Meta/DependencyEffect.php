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
    /** Oculta el campo mientras la condición se cumple (lo contrario de Visible). */
    case Hidden = 'hidden';

    /** El campo exige un valor cuando se cumple la condición. */
    case Required = 'required';

    /**
     * El campo se muestra pero no se puede modificar cuando se cumple la
     * condición. Lo escribe el sistema (fórmulas, reglas automáticas), no la
     * persona ni una integración externa.
     */
    case ReadOnly = 'readonly';
}
