<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/{entity}/options - every yes/no option of
 * an entity in one screen: who a record can belong to (assigned user, teams),
 * whether fields can be added, whether the list goes straight to editing and
 * whether the activity history is kept.
 *
 * An entity defined in code (a system entity) gets the same options. What
 * the administrator chooses there is kept as an exception to what the class
 * says; a scope the class does not declare gets the assigned user field and
 * the teams relation added by the catalog.
 */
#[AsController]
final class SchemaEntityOptionsPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/options', name: 'xplaya_admin_schema_entity_options', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $ownedByManager = !$this->synchronizer->isCodeDefined($entity);

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_options', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }

            try {
                if ($ownedByManager) {
                    $this->synchronizer->setCustomizable($entity, $request->request->getBoolean('isCustomizable'));
                    $this->synchronizer->setEditableByDefault($entity, $request->request->getBoolean('editableByDefault'));
                    $this->synchronizer->setRecordsHistory($entity, $request->request->getBoolean('recordsHistory'));
                    $this->synchronizer->setScope($entity, $request->request->getBoolean('ownScope'), $request->request->getBoolean('teamScope'));
                } else {
                    $this->synchronizer->setSystemEntityOptions(
                        $entity,
                        $request->request->getBoolean('isCustomizable'),
                        $request->request->getBoolean('editableByDefault'),
                        $request->request->getBoolean('recordsHistory'),
                    );
                    $this->synchronizer->setScope($entity, $request->request->getBoolean('ownScope'), $request->request->getBoolean('teamScope'));
                }
            } catch (\LogicException $e) {
                return $this->render($entity, $ownedByManager, $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $request->getSession()->getFlashBag()->add('success', 'Opciones guardadas.');

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        }

        return $this->render($entity, $ownedByManager, null);
    }

    private function render(string $entity, bool $ownedByManager, ?string $error, int $status = Response::HTTP_OK): Response
    {
        $meta = $this->entities->get($entity);

        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_options.html.twig', [
            'meta' => $meta,
            'ownedByManager' => $ownedByManager,
            'isCustomizable' => (bool) $this->synchronizer->isCustomizable($entity),
            'ownScope' => $meta->supportsOwnScope,
            'teamScope' => $meta->supportsTeamScope,
            'editableByDefault' => $meta->editableByDefault,
            'recordsHistory' => $meta->recordsHistory,
            'error' => $error,
        ]), $status);
    }
}
