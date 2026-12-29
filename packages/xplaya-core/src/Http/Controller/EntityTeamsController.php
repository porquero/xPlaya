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
 * POST /entities/{type}/{id}/teams - sets "Equipos" to exactly the
 * submitted list from the fixed audit strip on the detail view
 * (EntityDetailPageController). Same DataAccess::update() every other
 * write here already goes through, with a 'teams' payload - resolveTeams()
 * still decides what is actually allowed (TeamOutOfScopeException if the
 * actor, without full access, asks for a team outside their own), this
 * controller adds no authorization of its own.
 *
 * "Sets to exactly" on purpose, unlike EntityRelationAttachController's
 * attach/detach pair for HasMany relations: entity_team is a ManyToMany
 * junction, and DataAccess::replaceTeams() already replaces the full set in
 * one call - the modal on the detail page pre-loads the record's current
 * teams as removable chips precisely so that submitting really means "this
 * is now the whole list", not "add these".
 */
#[AsController]
final class EntityTeamsController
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

    #[Route(path: '/entities/{type}/{id}/teams', name: 'xplaya_entity_teams', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_teams', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $back = new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));

        if ($this->dataAccess->find($type, $id, $actor) === null) {
            $request->getSession()->getFlashBag()->add('error', sprintf('%s#%s no encontrado.', $type, $id));

            return $back;
        }

        $ids = array_values(array_unique(array_map('strval', $request->request->all('ids'))));

        try {
            $this->dataAccess->update($type, $id, ['teams' => $ids], $actor);
            $request->getSession()->getFlashBag()->add('success', 'Equipos actualizados.');
        } catch (AccessException) {
            $request->getSession()->getFlashBag()->add('error', 'No se pudieron cambiar los equipos (alguno está fuera de tu alcance).');
        }

        return $back;
    }
}
