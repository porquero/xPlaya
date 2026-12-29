<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/bulk-delete - version masiva de
 * EntityDeletePageController::__invoke(), misma logica de a un registro
 * repetida N veces: cada id pasa por DataAccess::delete() por separado,
 * fila por fila, con la MISMA resolucion de permiso own/team que el
 * borrado individual ya aplica - nunca un DELETE/UPDATE masivo directo
 * contra la tabla. Soft delete solamente (regla 9), igual que
 * EntityDeletePageController.
 *
 * A proposito no hay un "borrar todo lo que matchea la busqueda" en esta
 * primera version - "ids[]" es siempre la lista de checkboxes tildados en
 * la pagina actual (ver list.html.twig), nunca "todo lo que devuelve
 * $criteria->search" sin ids explicitos. Alcance acotado a la pagina
 * visible, mismo limite (MAX_LIMIT = 200) que ya impone
 * EntityListPageController.
 *
 * Un id fuera de alcance de este actor (permiso own/team que no llega a
 * ESA fila puntual), ya borrado, o que nunca existio, cuenta como fallo -
 * delete() tira AccessDeniedException en los tres casos (ver su propio
 * docblock) - nunca interrumpe el resto del lote: se sigue intentando
 * con los ids que quedan y se informa "N eliminados, M no se pudieron"
 * por flash al volver.
 */
#[AsController]
final class EntityBulkDeletePageController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/bulk-delete', name: 'xplaya_entity_bulk_delete', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_bulk_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        // Vuelve a la misma pagina/busqueda de la que partio - list.html.twig
        // manda estos tres como hidden inputs dentro del mismo <form> que
        // las casillas, para no perder el contexto de busqueda/paginacion
        // al volver (justo lo que Cristian pidio explicitamente).
        $redirectParams = ['type' => $type];
        $limit = $request->request->get('limit');
        if ($limit !== null && $limit !== '') {
            $redirectParams['limit'] = $limit;
        }
        $offset = $request->request->get('offset');
        if ($offset !== null && $offset !== '') {
            $redirectParams['offset'] = $offset;
        }
        $search = trim((string) $request->request->get('q', ''));
        if ($search !== '') {
            $redirectParams['q'] = $search;
        }

        /** @var array<int, string> $ids */
        $ids = array_values(array_filter(array_map(
            static fn (mixed $id): string => trim((string) $id),
            $request->request->all('ids'),
        ), static fn (string $id): bool => $id !== ''));

        if ($ids === []) {
            $request->getSession()->getFlashBag()->add('error', 'No se seleccionó ningún registro.');

            return new RedirectResponse($this->router->generate('xplaya_entity_list', $redirectParams));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $deleted = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $this->dataAccess->delete($type, $id, $actor);
                ++$deleted;
            } catch (AccessException) {
                ++$failed;
            }
        }

        if ($deleted > 0) {
            $request->getSession()->getFlashBag()->add('success', sprintf(
                '%d registro%s eliminado%s.',
                $deleted,
                $deleted === 1 ? '' : 's',
                $deleted === 1 ? '' : 's',
            ));
        }
        if ($failed > 0) {
            $request->getSession()->getFlashBag()->add('error', sprintf(
                '%d registro%s no se pudo%s eliminar (sin permiso sobre esa fila, o ya no existe).',
                $failed,
                $failed === 1 ? '' : 's',
                $failed === 1 ? '' : 'n',
            ));
        }

        return new RedirectResponse($this->router->generate('xplaya_entity_list', $redirectParams));
    }
}
