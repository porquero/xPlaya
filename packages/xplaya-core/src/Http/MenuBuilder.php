<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;
use Xplaya\Core\Http\Menu\EntityVisibilityInterface;
use Xplaya\Core\Http\Menu\MenuNode;

/**
 * Arma el arbol que _app_layout.html.twig termina pintando, a
 * partir de MenuGatewayInterface::findTree(). Vive en Http (no en Access)
 * porque resuelve tres cosas que son de esta capa: la etiqueta via
 * Http\Labels, la URL via el Router, y "esta seccion esta activa segun la
 * request actual" - las tres cosas que _app_layout.html.twig calculaba a
 * mano, item por item, antes de esta ronda.
 *
 * $security es el primer chequeo de ROLE_ADMIN de todo el motor que pasa
 * por PHP en vez de #[IsGranted] en un controlador - antes cada link
 * "solo admin" del sidebar era un {% if is_granted('ROLE_ADMIN') %} propio
 * en la plantilla; ahora es dato (MenuRow::requiresAdmin) y esto es lo que
 * lo hace cumplir, fila por fila, al armar el arbol.
 *
 * Un cuarto kind ('link') convive con 'entity'/'route':
 * ver hrefFor()/isActive() para donde se resuelve distinto.
 *
 * B020: un 'link' interno SI puede quedar activo (isActiveLink()) -
 * antes de ese fix, isActive() nunca marcaba un 'link' como activo, asi
 * que su grupo contenedor tampoco (anyActive() no encontraba ningun hijo
 * activo) y quedaba siempre colapsado al navegar a su URL, a diferencia
 * de cualquier otro item del mismo grupo.
 */
final class MenuBuilder
{
    public function __construct(
        private readonly MenuGatewayInterface $gateway,
        private readonly Labels $labels,
        private readonly UrlGeneratorInterface $router,
        private readonly RequestStack $requestStack,
        private readonly AuthorizationCheckerInterface $authChecker,
        private readonly EntityVisibilityInterface $visibility,
    ) {
    }

    /**
     * Administration screens a role can be given access to through a global
     * permission, by route name. Any other "administrators only" item stays
     * visible to administrators alone.
     */
    private const ROUTE_PERMISSIONS = [
        'xplaya_admin_automations' => 'automationManage',
        'xplaya_admin_print_templates' => 'printTemplateManage',
        'xplaya_admin_connectors' => 'connectorManage',
        'xplaya_admin_menu_list' => 'menuManage',
    ];

    /** @return list<MenuNode> */
    public function build(): array
    {
        return $this->toNodes($this->gateway->findTree(includeHidden: false));
    }

    /** @param array<string, mixed> $row */
    private function mayOpenAdminItem(array $row): bool
    {
        if ($this->authChecker->isGranted('ROLE_ADMIN')) {
            return true;
        }

        $permission = self::ROUTE_PERMISSIONS[(string) ($row['routeName'] ?? '')] ?? null;

        return $permission !== null && $this->authChecker->isGranted('xplaya.' . $permission);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<MenuNode>
     */
    private function toNodes(array $rows): array
    {
        $nodes = [];
        foreach ($rows as $row) {
            if ($row['requiresAdmin'] && !$this->mayOpenAdminItem($row)) {
                continue;
            }

            // Una entidad sin acceso de lectura no se ofrece en el menú.
            if ($row['kind'] === 'entity' && !$this->visibility->canSee((string) $row['entityType'])) {
                continue;
            }

            if ($row['kind'] === 'group') {
                $children = $this->toNodes($row['children']);
                if ($children === []) {
                    // Todo lo de adentro quedo oculto, o requiere un
                    // ROLE_ADMIN que este usuario no tiene - un grupo
                    // vacio no se muestra, un desplegable sin nada adentro
                    // no tiene sentido.
                    continue;
                }

                $nodes[] = new MenuNode(
                    'group',
                    $this->labels->resolve($row['labelKey'], $row['labelDefault']),
                    $row['icon'],
                    null,
                    $this->anyActive($children),
                    $children,
                );
                continue;
            }

            $nodes[] = new MenuNode(
                $row['kind'],
                $row['kind'] === 'entity'
                    ? $this->labels->entityPlural($row['entityType'], $row['labelDefault'])
                    : $this->labels->resolve($row['labelKey'], $row['labelDefault']),
                $row['icon'],
                $this->hrefFor($row),
                $this->isActive($row),
            );
        }

        return $nodes;
    }

    /**
     * 'link' es el unico kind cuyo href no lo arma el Router -
     * $row['url'] ya es la URL final (interna, empezando con "/", o
     * externa) tal cual la guardo MenuAdministrator::createLink()/
     * updateItem(), sin resolver contra ninguna ruta de Symfony.
     *
     * @param array<string, mixed> $row
     */
    private function hrefFor(array $row): string
    {
        return match ($row['kind']) {
            'entity' => $this->router->generate('xplaya_entity_list', ['type' => $row['entityType']]),
            'link' => (string) $row['url'],
            default => $this->router->generate((string) $row['routeName']),
        };
    }

    /**
     * Un 'link' EXTERNO (empieza con "http(s)://") sigue sin poder
     * quedar activo - no hay ninguna request de esta app contra la cual
     * compararlo. Uno INTERNO (empieza con "/") sí tiene una URL real
     * dentro de esta misma app, aunque MenuAdministrator::createLink()
     * nunca la ata a ninguna ruta de Symfony (a proposito - la URL de un
     * 'link' es editable despues de creado, no es identidad congelada
     * como routeName/entityType) - se compara el path contra la request
     * actual en vez de contra `_route`, que es lo unico que sí tenemos
     * para asegurarnos. Ver isActiveLink().
     *
     * @param array<string, mixed> $row
     */
    private function isActive(array $row): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return false;
        }

        if ($row['kind'] === 'link') {
            return $this->isActiveLink((string) $row['url'], $request);
        }

        if ($row['kind'] === 'entity') {
            return $request->attributes->get('type') === $row['entityType'];
        }

        $currentRoute = (string) $request->attributes->get('_route', '');
        $prefix = (string) ($row['activeRoutePrefix'] ?? $row['routeName']);

        return $currentRoute !== '' && $prefix !== '' && str_starts_with($currentRoute, $prefix);
    }

    /**
     * B020: comparacion por PATH exacto (sin barra final), no por
     * prefijo como 'route' - un link no tiene la nocion de "sub-rutas"
     * de un routeName real, es una URL suelta. Si algun dia hace falta
     * que un link tambien quede activo en una URL "debajo" de la suya,
     * este es el lugar para agregar esa variante (opt-in, no default,
     * para no marcar activo de mas algo que el admin no pidio).
     */
    private function isActiveLink(string $url, Request $request): bool
    {
        if (!str_starts_with($url, '/')) {
            return false;
        }

        $linkPath = (string) parse_url($url, PHP_URL_PATH);

        return rtrim($linkPath, '/') === rtrim($request->getPathInfo(), '/');
    }

    /** @param list<MenuNode> $children */
    private function anyActive(array $children): bool
    {
        foreach ($children as $child) {
            if ($child->active) {
                return true;
            }
        }

        return false;
    }
}
