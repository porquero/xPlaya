<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET /admin/schema/entities - el Entity Manager real, a
 * diferencia del CRUD de registros: lista TODAS las entidades
 * que EntityMetaProviderInterface::all() conoce hoy (escritas a mano via
 * EntityRegistry, y creadas por un administrador via SchemaSynchronizer).
 * Es exactamente lo que quedaba pendiente de que existiera este
 * módulo: "gobernar entity_definition/field_definition por rol es una capa
 * de permisos protegiendo una puerta que nadie usa" - acá la puerta pasa a
 * ser #[IsGranted('ROLE_ADMIN')], un eje aparte del motor de permisos por
 * fila/campo, nunca ese motor mismo.
 *
 * A pedido de Cristian, la lista se separa en dos pestañas por origen -
 * "Usuario" (creadas por un administrador via createEntity(), la vista por
 * defecto) y "Sistema" (EntityRegistry: Account, Contact, Task, User, Team,
 * Role) - usando `SchemaSynchronizer::isCodeDefined()`, el mismo chequeo que
 * ya usa `SchemaEntityDetailPageController` para decidir si "Borrar
 * entidad" tiene sentido. Una entidad de código abierta a personalización
 * (`enableCustomization()`) sigue siendo "Sistema": el origen no cambia
 * porque tenga campos agregados encima.
 */
#[AsController]
final class SchemaOverviewPageController
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly SchemaSynchronizer $synchronizer,
        private readonly Environment $twig,
    ) {
    }

    /** Entidades que el propio sistema siembra y que se muestran en la pestaña "Sistema". */
    private const SYSTEM_SEEDED = ['Moneda'];

    #[Route(path: '/admin/schema/entities', name: 'xplaya_admin_schema_list', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(): Response
    {
        $entities = $this->entities->all();
        ksort($entities);

        $userEntities = [];
        $systemEntities = [];
        foreach ($entities as $name => $meta) {
            // Moneda es una entidad sembrada por el sistema: se lista en "Sistema" aunque no sea de código.
            if ($this->synchronizer->isCodeDefined($name) || in_array($name, self::SYSTEM_SEEDED, true)) {
                $systemEntities[$name] = $meta;
            } else {
                $userEntities[$name] = $meta;
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/list.html.twig', [
            'userEntities' => $userEntities,
            'systemEntities' => $systemEntities,
        ]));
    }
}
