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
 * POST /admin/schema/entities/{entity}/fields/{field}/enum-values/{valueId}/delete -
 * borrado lógico (regla 9, SchemaSynchronizer::deleteEnumValue()). Una fila
 * que ya tenga este valor guardado lo conserva tal cual, crudo, sin
 * resolver a ninguna etiqueta - mismo criterio que un campo deprecated.
 */
#[AsController]
final class SchemaFieldEnumValueDeleteController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/fields/{field}/enum-values/{valueId}/delete', name: 'xplaya_admin_schema_field_enum_value_delete', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, string $field, string $valueId, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_field_enum_value_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->synchronizer->deleteEnumValue($entity, $field, $valueId);
            $request->getSession()->getFlashBag()->add('success', 'Valor borrado.');
        } catch (\LogicException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_schema_field_enum_values', ['entity' => $entity, 'field' => $field]));
    }
}
