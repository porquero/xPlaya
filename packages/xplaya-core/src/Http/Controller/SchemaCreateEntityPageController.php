<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/new - el equivalente web de
 * xplaya:schema:create-entity, llamando al MISMO
 * SchemaSynchronizer::createEntity() que el comando de consola, sin
 * duplicar ninguna validación: si el nombre ya existe, o si el
 * CREATE TABLE no verifica contra information_schema, el mensaje que se
 * muestra es exactamente el que SchemaSynchronizer lanza.
 *
 * Priority 10, mismo motivo que EntityCreatePageController: sin
 * ella, esta ruta compite con /admin/schema/entities/{entity} por el
 * segmento "new".
 */
#[AsController]
final class SchemaCreateEntityPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/new', name: 'xplaya_admin_schema_entity_new', methods: ['GET', 'POST'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            // ownScope/teamScope nacen tildados: el caso común es una
            // entidad de negocio, que SIEMPRE quiere la franja de
            // auditoría - destildar es la excepción explícita para una
            // entidad auxiliar/técnica, no el default.
            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_new.html.twig', [
                'values' => ['label' => '', 'labelPlural' => '', 'name' => '', 'table' => '', 'ownScope' => true, 'teamScope' => true, 'editableByDefault' => false],
                'error' => null,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_create_entity', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $values = [
            'label' => trim((string) $request->request->get('label', '')),
            'labelPlural' => trim((string) $request->request->get('labelPlural', '')),
            'name' => trim((string) $request->request->get('name', '')),
            'table' => trim((string) $request->request->get('table', '')),
            'ownScope' => $request->request->has('ownScope'),
            'teamScope' => $request->request->has('teamScope'),
            'editableByDefault' => $request->request->has('editableByDefault'),
        ];

        try {
            $this->synchronizer->createEntity(
                $values['name'],
                $values['table'],
                supportsOwnScope: $values['ownScope'],
                supportsTeamScope: $values['teamScope'],
                editableByDefault: $values['editableByDefault'],
                label: $values['label'] === '' ? null : $values['label'],
                labelPlural: $values['labelPlural'] === '' ? null : $values['labelPlural'],
            );

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $values['name']]));
        } catch (\LogicException|\InvalidArgumentException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_new.html.twig', [
                'values' => $values,
                'error' => $e->getMessage(),
            ]));
        }
    }
}
