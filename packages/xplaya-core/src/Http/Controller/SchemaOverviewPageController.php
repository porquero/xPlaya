<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;

/**
 * GET /admin/schema/entities - el Entity Manager real (docs/17), a
 * diferencia del CRUD de registros de docs/14: lista TODAS las entidades
 * que EntityMetaProviderInterface::all() conoce hoy (escritas a mano via
 * EntityRegistry, y creadas por un administrador via SchemaSynchronizer -
 * CompositeEntityMetaProvider ya las combina, esta pantalla no distingue
 * el origen). Es exactamente lo que docs/10 §7 dejó pendiente de que
 * existiera este módulo: "gobernar entity_definition/field_definition por
 * rol es una capa de permisos protegiendo una puerta que nadie usa" - acá
 * la puerta pasa a ser #[IsGranted('ROLE_ADMIN')], un eje aparte del motor
 * de permisos por fila/campo, nunca ese motor mismo (docs/17).
 */
#[AsController]
final class SchemaOverviewPageController
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/schema/entities', name: 'xplaya_admin_schema_list', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(): Response
    {
        $entities = $this->entities->all();
        ksort($entities);

        return new Response($this->twig->render('@XplayaCore/admin/schema/list.html.twig', [
            'entities' => $entities,
        ]));
    }
}
