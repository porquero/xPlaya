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
 * POST /admin/schema/entities/{entity}/fields/{field}/enum-source - fija o
 * borra la entidad fuente de un campo Lista (B034,
 * SchemaSynchronizer::setFieldEnumSource()), alternativa al catálogo
 * manual de valores que ya administra
 * SchemaFieldEnumValuesPageController - vive en su propio controlador,
 * mismo criterio "un botón, un controlador" que el resto de
 * /admin/schema, aunque los dos terminen redirigiendo a la misma pantalla
 * ("Valores"), que es donde field_enum_values.html.twig muestra el
 * selector de origen arriba del catálogo manual.
 *
 * Un valor vacío en el <select> se traduce a null (vuelve al catálogo
 * manual) - no hay una opción "borrar" separada, a diferencia del
 * catálogo de valores, porque acá no hay nada que perder: el catálogo
 * manual, si tenía filas, sigue exactamente como estaba.
 */
#[AsController]
final class SchemaFieldEnumSourceController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/fields/{field}/enum-source', name: 'xplaya_admin_schema_field_enum_source', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, string $field, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_field_enum_source', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $sourceEntity = trim((string) $request->request->get('sourceEntity', ''));

        try {
            $this->synchronizer->setFieldEnumSource($entity, $field, $sourceEntity === '' ? null : $sourceEntity);
        } catch (\LogicException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_schema_field_enum_values', ['entity' => $entity, 'field' => $field]));
    }
}
