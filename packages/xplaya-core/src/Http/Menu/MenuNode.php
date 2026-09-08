<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Menu;

/**
 * Un nodo ya resuelto del menu (docs/28): etiqueta ya traducida, href ya
 * armado, estado activo ya calculado - _app_layout.html.twig solo itera y
 * pinta, no decide nada (mismo reparto de responsabilidades que
 * Http\Labels/EntityFormFields: la logica vive en PHP, Twig se queda
 * tonto). $children solo es no vacio para kind === 'group'.
 */
final class MenuNode
{
    /** @param list<self> $children */
    public function __construct(
        public readonly string $kind,
        public readonly string $label,
        public readonly string $icon,
        public readonly ?string $href,
        public readonly bool $active,
        public readonly array $children = [],
    ) {
    }
}
