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
use Xplaya\Core\Access\Exception\FormulaException;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/{entity}/formula - la pantalla "Fórmulas"
 * del detalle de entidad, sobre
 * SchemaSynchronizer::setEntityFormula(). Es UNA pantalla por entidad, no
 * una por campo: un solo textarea de ancho completo con un script de
 * líneas "campo: expresión" - la corrección de Cristian al primer corte de
 * esto, que era un formulario por campo y no era mantenible a medida que
 * una entidad crece.
 *
 * Hasta B032 había DOS textareas, una por evento ("Al crear"/"Al
 * actualizar") - Cristian pidió sacar la opción "Al crear" y que el único
 * script que queda corra siempre, en cualquiera de los dos eventos, para
 * no tener que duplicar la misma fórmula en dos cajas.
 *
 * Funciona para cualquier entidad que EntityMetaProviderInterface reconozca
 * - de código o de base, gestionada o no - porque
 * xplaya_entity_formula es independiente de xplaya_entity_definition.
 */
#[AsController]
final class SchemaEntityFormulaPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/formula', name: 'xplaya_admin_schema_entity_formula', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $meta = $this->entities->get($entity);

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_formula.html.twig', [
                'entity' => $entity,
                'values' => [
                    'formula' => $meta->formula ?? '',
                ],
                'error' => null,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_formula', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $values = [
            'formula' => trim((string) $request->request->get('formula', '')),
        ];

        try {
            $this->synchronizer->setEntityFormula(
                $entity,
                $values['formula'] === '' ? null : $values['formula'],
            );

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        } catch (\LogicException|FormulaException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_formula.html.twig', [
                'entity' => $entity,
                'values' => $values,
                'error' => $e->getMessage(),
            ]), 422);
        }
    }
}
