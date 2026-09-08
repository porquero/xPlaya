<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;

/**
 * POST /admin/menu/reorder (docs/28) - lo que dispara el JS de
 * admin/menu/list.html.twig al soltar un item arrastrado (assets/app.js,
 * SortableJS). JSON en vez de form+redirect porque es la unica accion de
 * esta ronda que necesita responder sin recargar la pagina (arrastrar y
 * soltar pierde sentido si cada movimiento recarga todo).
 *
 * Nunca confia en que el cliente mando exactamente los hijos que ese
 * padre ya tenia (ver el docblock de MenuGatewayInterface::reorder()): un
 * conjunto distinto - algo agregado, sacado, o de otro padre, sea por un
 * bug del JS o por alguien pegando un fetch a mano - se rechaza entero
 * antes de tocar la base.
 */
#[AsController]
final class MenuAdminReorderController
{
    public function __construct(
        private readonly MenuGatewayInterface $menu,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/menu/reorder', name: 'xplaya_admin_menu_reorder', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !isset($payload['orderedIds']) || !is_array($payload['orderedIds'])) {
            return new JsonResponse(['error' => 'Payload invalido.'], 400);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_menu_reorder', (string) ($payload['_csrf_token'] ?? '')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $parentId = isset($payload['parentId']) && $payload['parentId'] !== '' ? (string) $payload['parentId'] : null;
        $orderedIds = array_map(strval(...), $payload['orderedIds']);

        $current = $this->currentChildrenIds($parentId);
        if ($current === null || !$this->sameSet($current, $orderedIds)) {
            return new JsonResponse(['error' => 'El conjunto de items no coincide con el actual.'], 409);
        }

        $this->menu->reorder($parentId, $orderedIds);

        return new JsonResponse(['ok' => true]);
    }

    /** @return list<string>|null */
    private function currentChildrenIds(?string $parentId): ?array
    {
        $tree = $this->menu->findTree(includeHidden: true);

        if ($parentId === null) {
            return array_map(static fn (array $row): string => $row['id'], $tree);
        }

        foreach ($tree as $row) {
            if ($row['id'] === $parentId && $row['kind'] === 'group') {
                return array_map(static fn (array $child): string => $child['id'], $row['children']);
            }
        }

        return null;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private function sameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }
}
