<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Xplaya\Core\Http\MenuBuilder;

/**
 * Expone Http\MenuBuilder a _app_layout.html.twig (docs/28): un solo
 * `main_menu()` que devuelve el arbol ya resuelto (Http\Menu\MenuNode[]),
 * mismo criterio que Twig\LabelExtension - la plantilla no decide nada,
 * solo itera lo que esto le da.
 */
final class MenuExtension extends AbstractExtension
{
    public function __construct(private readonly MenuBuilder $menu)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('main_menu', fn (): array => $this->menu->build()),
        ];
    }
}
