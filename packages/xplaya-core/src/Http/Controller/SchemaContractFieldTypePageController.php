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
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * POST /admin/schema/entities/{entity}/type-change-jobs/{job}/contract
 * (B008) - el equivalente web de
 * `xplaya:schema:contract-field-type`: deprecia el campo
 * viejo de un cambio de tipo ya "applied"
 * (SchemaSynchronizer::contractFieldTypeChange()).
 *
 * Al fallar (job todavía no "applied", u otro \LogicException) vuelve a
 * la página del job con el error en flash, para que el administrador siga
 * viendo el estado; al tener éxito redirige al detalle de la entidad,
 * porque ahí es donde el resultado se vuelve visible - el campo viejo
 * pasando a "deprecated" en la tabla de Campos.
 */
#[AsController]
final class SchemaContractFieldTypePageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/type-change-jobs/{job}/contract', name: 'xplaya_admin_schema_type_change_contract', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, string $job, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_type_change_contract', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->synchronizer->contractFieldTypeChange($job);
            $request->getSession()->getFlashBag()->add(
                'success',
                'Campo viejo retirado (deprecated) - su columna y sus datos no se borraron.',
            );
        } catch (\LogicException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_type_change_job', [
                'entity' => $entity,
                'job' => $job,
            ]));
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
    }
}
