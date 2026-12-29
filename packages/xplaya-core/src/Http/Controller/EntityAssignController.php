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
 * POST /entities/{type}/{id}/assign - reassigns "Usuario asignado" from the
 * fixed audit strip on the detail view (EntityDetailPageController), without
 * going through the full edit form. Not a new write path: it is
 * DataAccess::update() with a single-key payload, so assertMayAssign()
 * enforces exactly the same GlobalPermission::Assignment check it already
 * enforces for the regular edit form - this controller adds no permission
 * logic of its own, only a shorter route to the existing one.
 *
 * Same "read before write" reasoning as EntityRelationAttachController:
 * find() first, so this endpoint cannot be used to probe whether an id
 * exists behind an actor's own access.
 */
#[AsController]
final class EntityAssignController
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

    #[Route(path: '/entities/{type}/{id}/assign', name: 'xplaya_entity_assign', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_assign', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $back = new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));

        if ($this->dataAccess->find($type, $id, $actor) === null) {
            $request->getSession()->getFlashBag()->add('error', sprintf('%s#%s no encontrado.', $type, $id));

            return $back;
        }

        $raw = (string) $request->request->get('assignedUserId', '');

        try {
            $this->dataAccess->update($type, $id, ['assignedUserId' => $raw === '' ? null : $raw], $actor);
            $request->getSession()->getFlashBag()->add('success', 'Usuario asignado actualizado.');
        } catch (AccessException) {
            $request->getSession()->getFlashBag()->add('error', 'No se pudo cambiar el usuario asignado (sin permiso).');
        }

        return $back;
    }
}
