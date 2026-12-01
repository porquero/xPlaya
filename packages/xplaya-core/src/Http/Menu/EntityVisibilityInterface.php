<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Menu;

/**
 * Qué entidades puede ver en el menú la persona que tiene la sesión
 * abierta. Es un puerto aparte para que MenuBuilder no dependa del motor
 * de permisos ni de la sesión.
 */
interface EntityVisibilityInterface
{
    public function canSee(string $entityType): bool;
}
