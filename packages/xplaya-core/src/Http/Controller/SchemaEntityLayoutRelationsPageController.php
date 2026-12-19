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
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/{entity}/layout/relations (B048, pedido
 * de Cristian: "En el panel inferior de una entidad padre, los botones
 * como #create-child-modal, #attach-modal u otro en el futuro son
 * opcionales según contexto del proceso y relación padre-hijo" - "un
 * apartado aparte de la entidad", inspirado en el Layout Manager de
 * EspoCRM) - a diferencia de "Lista compacta" (SchemaEntityLayoutSmallListPageController,
 * layout/small-list), que fija el default GLOBAL de esta entidad como
 * HIJO de cualquier padre, esta pantalla vive en la entidad PADRE y deja
 * pisar ese default para UNA relación puntual: "para Cuenta→Contacto sí
 * mostrar 'Seleccionar registros relacionados', para Cuenta→Factura no".
 *
 * Solo lista las relaciones que de verdad llegan a tener estos botones en
 * el panel de registros relacionados - misma condición que
 * EntityDetailPageController::relatedSections() usa para construir cada
 * sección (HasMany por clave foránea, o ManyToMany administrada vía
 * Entity Manager); una relación fuera de esa condición (BelongsTo, o un
 * ManyToMany hardcodeado como Task.teams) nunca aparece en el panel, así
 * que no tiene ningún botón que mostrar u ocultar.
 *
 * Tres estados por botón, no dos: "Heredar" (null, el default - usa lo
 * que la entidad hija ya trae en su propio layout/small-list), "Mostrar"
 * (true) y "Ocultar" (false) - un <select>, no un checkbox, porque
 * "heredar" es un estado real y distinto de "mostrar", no la ausencia de
 * una marca. Un solo "Guardar" para todas las relaciones de la pantalla a
 * la vez (Admin\SchemaSynchronizer::setRelationButtonLayout()), mismo
 * criterio "un solo golpe" que B046 (Http\Controller\
 * SchemaFieldEnumValuesPageController).
 *
 * El botón "Nuevo {hijo}" solo es relevante para una relación HasMany por
 * clave foránea (ManyToMany nunca lo tiene, ver EntityDetailPageController::
 * relatedSections()::canCreateChild) - la plantilla omite ese control para
 * una fila ManyToMany en vez de mostrar un <select> que nunca tendría
 * efecto.
 */
#[AsController]
final class SchemaEntityLayoutRelationsPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout/relations', name: 'xplaya_admin_schema_entity_layout_relations', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $meta = $this->entities->get($entity);

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_relations.html.twig', [
                'meta' => $meta,
                'relations' => $this->relationsView($this->eligibleRelations($meta)),
                'error' => null,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_layout_relations', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $settingsByRelationName = $this->parseSettings($request, $this->eligibleRelations($meta));

        try {
            $this->synchronizer->setRelationButtonLayout($entity, $settingsByRelationName);

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        } catch (\LogicException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_relations.html.twig', [
                'meta' => $meta,
                'relations' => $this->relationsView($this->eligibleRelations($meta)),
                'error' => $e->getMessage(),
            ]));
        }
    }

    /**
     * Misma condición exacta que EntityDetailPageController::
     * relatedSections() usa para decidir si una relación entra al panel -
     * copiada a propósito, no extraída a un helper compartido (mismo
     * criterio de duplicación entre pantallas de "Layout" que ya rige,
     * ver el docblock de SchemaEntityLayoutSmallListPageController).
     *
     * @return array<int, RelationDefinition>
     */
    private function eligibleRelations(EntityMeta $meta): array
    {
        return array_values(array_filter(
            $meta->relations,
            static function (RelationDefinition $relation): bool {
                $isForeignKeyHasMany = $relation->type === RelationType::HasMany && $relation->viaTable === null;
                $isManagedManyToMany = $relation->type === RelationType::ManyToMany && $relation->viaTable !== null && $relation->isManaged;

                // HasOne (uno a uno) no tiene panel ni botones, pero sí se puede
                // mostrar/ocultar y ordenar.
                return $isForeignKeyHasMany || $isManagedManyToMany || $relation->type === RelationType::HasOne;
            },
        ));
    }

    /**
     * Vista plana para la plantilla - a diferencia de RelationDefinition
     * (que expone RelationType, un enum), esto le evita a la plantilla
     * tener que conocer nada del motor: solo lo que necesita para pintar
     * cada fila y preseleccionar el <select> correcto.
     *
     * @param array<int, RelationDefinition> $eligible
     * @return array<int, array{name: string, targetEntity: string, isForeignKeyHasMany: bool, showCreateButton: ?bool, showAttachButton: ?bool, visible: bool}>
     */
    private function relationsView(array $eligible): array
    {
        usort($eligible, static fn (RelationDefinition $a, RelationDefinition $b): int => ($a->position ?? PHP_INT_MAX) <=> ($b->position ?? PHP_INT_MAX));

        return array_map(
            static fn (RelationDefinition $relation): array => [
                'name' => $relation->name,
                'targetEntity' => $relation->targetEntity,
                'isForeignKeyHasMany' => $relation->type === RelationType::HasMany && $relation->viaTable === null,
                'isOneToOne' => $relation->type === RelationType::HasOne,
                'showCreateButton' => $relation->showCreateButton,
                'showAttachButton' => $relation->showAttachButton,
                'visible' => $relation->visible,
                'gridEdit' => $relation->gridEdit,
            ],
            $eligible,
        );
    }

    /**
     * @param array<int, RelationDefinition> $eligible
     * @return array<string, array{showCreateButton: ?bool, showAttachButton: ?bool, visible: bool, position: ?int, gridEdit: bool}>
     */
    private function parseSettings(Request $request, array $eligible): array
    {
        $settings = [];
        $visible = $request->request->all('visible');
        $gridEdit = $request->request->all('gridEdit');
        $order = array_flip(array_map('strval', array_values($request->request->all('order'))));
        foreach ($eligible as $relation) {
            $settings[$relation->name] = [
                'visible' => isset($visible[$relation->name]),
                'gridEdit' => isset($gridEdit[$relation->name]),
                'position' => $order[$relation->name] ?? null,
                'showCreateButton' => $this->parseTriState($request, 'showCreateButton', $relation->name),
                'showAttachButton' => $this->parseTriState($request, 'showAttachButton', $relation->name),
            ];
        }

        return $settings;
    }

    private function parseTriState(Request $request, string $field, string $relationName): ?bool
    {
        $raw = $request->request->all($field)[$relationName] ?? 'inherit';

        return match ($raw) {
            'show' => true,
            'hide' => false,
            default => null,
        };
    }
}
