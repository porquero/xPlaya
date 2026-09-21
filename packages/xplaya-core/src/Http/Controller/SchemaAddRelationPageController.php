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
 * GET/POST /admin/schema/entities/{entity}/relations/new - la
 * administración de relaciones pedida, modelada en el estilo de
 * EspoCRM's Entity Manager (https://docs.espocrm.com/administration/entity-manager/#relationships),
 * sin self-relations y una sola relación por par de entidades en cualquiera
 * de sus tres formas. "Muchos a uno"/"Uno a muchos" delegan en
 * SchemaSynchronizer::createRelation() (este controlador solo traduce "tipo
 * elegido desde $entity" a los parámetros manyEntity/oneEntity que ese
 * método espera - la columna FK termina en la tabla de la entidad
 * "muchos", nunca en $entity porque sí); "Muchos a muchos" (B004) delega en
 * createManyToManyRelation(), que además crea una tabla puente dedicada
 * nueva - $entity siempre es la primera entidad del par acá, el orden no
 * tiene significado real para ese método.
 */
#[AsController]
final class SchemaAddRelationPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/relations/new', name: 'xplaya_admin_schema_relation_new', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        // A diferencia de agregar un campo, relacionar $entity con otra
        // entidad no siempre le agrega una columna a $entity - solo la
        // agrega cuando $entity termina siendo el lado "muchos"
        // (relationDirection = manyToOne). El otro lado (oneEntity) puede
        // ser cualquier entidad reconocida, gestionable o no - no hace
        // falta habilitar personalización ahí para nada.
        $otherEntities = array_values(array_filter(
            array_keys($this->entities->all()),
            static fn (string $name): bool => $name !== $entity,
        ));
        sort($otherEntities);

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/relation_new.html.twig', [
                'entity' => $entity,
                'otherEntities' => $otherEntities,
                'values' => $this->emptyValues(),
                'error' => null,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_add_relation', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $values = [
            'direction' => (string) $request->request->get('direction', ''),
            'otherEntity' => trim((string) $request->request->get('otherEntity', '')),
            'belongsToName' => trim((string) $request->request->get('belongsToName', '')),
            'hasManyName' => trim((string) $request->request->get('hasManyName', '')),
            'fkColumn' => trim((string) $request->request->get('fkColumn', '')),
            'viaTable' => trim((string) $request->request->get('viaTable', '')),
        ];

        $error = null;

        if (!in_array($values['direction'], ['manyToOne', 'oneToMany', 'manyToMany'], true)) {
            $error = 'Elegí el tipo de relación.';
        }

        if ($error === null && $values['direction'] === 'manyToMany') {
            try {
                $this->synchronizer->createManyToManyRelation(
                    $entity,
                    $values['belongsToName'],
                    $values['otherEntity'],
                    $values['hasManyName'],
                    $values['viaTable'],
                );

                return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
            } catch (\LogicException|\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        } elseif ($error === null) {
            // manyToOne: $entity tiene una -> $entity es el lado "muchos".
            // oneToMany: $entity tiene muchas -> $entity es el lado "uno".
            [$manyEntity, $oneEntity] = $values['direction'] === 'manyToOne'
                ? [$entity, $values['otherEntity']]
                : [$values['otherEntity'], $entity];

            try {
                $this->synchronizer->createRelation(
                    $manyEntity,
                    $oneEntity,
                    $values['belongsToName'],
                    $values['hasManyName'],
                    $values['fkColumn'],
                );

                return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
            } catch (\LogicException|\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/relation_new.html.twig', [
            'entity' => $entity,
            'otherEntities' => $otherEntities,
            'values' => $values,
            'error' => $error,
        ]));
    }

    /** @return array{direction: string, otherEntity: string, belongsToName: string, hasManyName: string, fkColumn: string, viaTable: string} */
    private function emptyValues(): array
    {
        return [
            'direction' => '',
            'otherEntity' => '',
            'belongsToName' => '',
            'hasManyName' => '',
            'fkColumn' => '',
            'viaTable' => '',
        ];
    }
}
