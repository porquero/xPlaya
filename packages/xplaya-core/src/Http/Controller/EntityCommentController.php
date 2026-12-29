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
use Xplaya\Core\Access\ActivityLog;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/{id}/comments - un comentario sobre un registro.
 *
 * Basta con poder LEER el registro: comentar no modifica ninguno de sus
 * campos. Se comprueba con el mismo DataAccess::find() de cualquier lectura,
 * así que un registro fuera del alcance de la persona responde como si no
 * existiera.
 */
#[AsController]
final class EntityCommentController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly ActivityLog $activityLog,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/comments', name: 'xplaya_entity_comment', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_comment', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        try {
            $record = $this->dataAccess->find($type, $id, $actor);
        } catch (AccessException) {
            $record = null;
        }
        if ($record === null || !$meta->recordsHistory) {
            throw new NotFoundHttpException(sprintf('%s#%s not found.', $type, $id));
        }

        $back = new RedirectResponse($this->router->generate($this->entities->get($type)->editableByDefault ? 'xplaya_entity_edit' : 'xplaya_entity_detail', ['type' => $type, 'id' => $id]));

        try {
            $this->activityLog->recordComment($meta, $id, $actor, (string) $request->request->get('body'));
        } catch (\InvalidArgumentException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());

            return $back;
        }

        $request->getSession()->getFlashBag()->add('success', 'Comentario agregado.');

        return $back;
    }
}
