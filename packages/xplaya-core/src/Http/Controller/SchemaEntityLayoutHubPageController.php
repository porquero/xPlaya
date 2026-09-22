<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;

/**
 * GET /admin/schema/entities/{entity}/layout - pedido de Cristian, verbatim:
 * "Debe estar dentro de la sección 'Layout', esta agrupará todo lo
 * relacionado a las vistas de registros de entidades, ahora Detalle y
 * Lista, en el futuro otros como Detalle Móvil, Lista Móvil".
 *
 * Antes de esto "Layout" era una sola pantalla (el editor de
 * detalle/formulario de B019). Ahora es un HUB: una pantalla intermedia
 * que agrupa todas las vistas de registro de una entidad que son
 * administrables - hoy Detalle (SchemaEntityLayoutDetailPageController,
 * B019) y Lista (SchemaEntityLayoutListPageController, B040) - de forma
 * que sumar una vista nueva el día de mañana (Detalle Móvil, Lista Móvil)
 * sea agregar un ítem a SECTIONS, nunca una pantalla ni una ruta más para
 * llegar a "Layout" desde el detalle de entidad.
 *
 * SECTIONS es la única lista que hace falta tocar para sumar una vista -
 * el propio route name le da el href (path()), así que no hay ninguna URL
 * a mano en la plantilla.
 */
#[AsController]
final class SchemaEntityLayoutHubPageController
{
    /**
     * @var array<int, array{route: string, icon: string, label: string, description: string}>
     */
    private const SECTIONS = [
        [
            'route' => 'xplaya_admin_schema_entity_layout_detail',
            'icon' => 'ti ti-layout-grid',
            'label' => 'Detalle',
            'description' => 'Organizar los campos del detalle y del formulario de alta/edición en filas y columnas.',
        ],
        [
            'route' => 'xplaya_admin_schema_entity_layout_list',
            'icon' => 'ti ti-columns',
            'label' => 'Lista',
            'description' => 'Elegir qué campos muestra la vista lista, y en qué orden.',
        ],
    ];

    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout', name: 'xplaya_admin_schema_entity_layout', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_hub.html.twig', [
            'meta' => $this->entities->get($entity),
            'sections' => self::SECTIONS,
        ]));
    }
}
