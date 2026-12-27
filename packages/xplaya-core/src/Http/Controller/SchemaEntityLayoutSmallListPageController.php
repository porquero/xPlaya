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
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Http\ColumnLinks;
use Xplaya\Core\Http\NumberFields;
use Xplaya\Core\Http\RelatedPathCatalog;
use Xplaya\Core\Http\RelatedPathValues;

/**
 * GET/POST /admin/schema/entities/{entity}/layout/small-list (B041, pedido
 * de Cristian: "Agrega otra configuración para layout/smallList. Esta es
 * la que se muestra en la vista de la entidad Padre") - qué campos
 * muestra la tabla COMPACTA de esta entidad cuando aparece como hijo en el
 * panel de registros relacionados de un padre
 * (EntityDetailPageController::relatedSections()), y en qué orden -
 * independiente de la pantalla "Lista" (esa es la vista lista propia de
 * la entidad, /entities/{tipo}) y de xplaya_entity_definition, porque
 * xplaya_entity_small_list_layout es una tabla propia (ver el docblock de
 * SmallListLayoutGatewayInterface).
 *
 * Desde B048 también fija, con dos checkboxes, el default GLOBAL de
 * mostrar/ocultar los botones "Nuevo"/"Seleccionar registros
 * relacionados" del panel de arriba para ESTA entidad como hijo de
 * CUALQUIER padre - una relación padre-hijo puntual puede pisar ese
 * default desde su propio apartado, SchemaEntityLayoutRelationsPageController
 * ("Botones de relaciones", en la entidad PADRE).
 *
 * Copia deliberada de SchemaEntityLayoutListPageController - mismo
 * mecanismo (form plano + redirect, sin JSON, más el segundo array plano
 * `widths` - ver el docblock de esa clase sobre el pedido que lo motiva),
 * solo cambia el método de SchemaSynchronizer que llama y de dónde lee el
 * estado inicial ($meta->smallListFields/$meta->layout->
 * smallListColumnWidths en vez de $meta->layout->listFields/
 * listColumnWidths). Mismo criterio de duplicación entre pantallas de
 * "Layout" que ya rige (Detalle vs Lista son clases separadas, no una
 * sola parametrizada) - agregar una vista nueva es agregar su propio
 * controlador/plantilla, nunca ramificar uno existente.
 */
#[AsController]
final class SchemaEntityLayoutSmallListPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly RelatedPathValues $relatedValues,
        private readonly RelatedPathCatalog $relatedCatalog,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout/small-list', name: 'xplaya_admin_schema_entity_layout_small_list', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $meta = $this->entities->get($entity);

        if (!$request->isMethod('POST')) {
            // "Copiar de Lista": parte de las columnas (y anchos) de la lista
            // completa. No guarda nada hasta pulsar Guardar.
            $copied = $request->query->getBoolean('copiar');
            $shown = $copied ? $meta->layout->listFields : $meta->smallListFields;

            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_small_list.html.twig', [
                'meta' => $meta,
                'shown' => $shown,
                'available' => $this->availableFields($meta, $shown),
                'widths' => $copied ? $meta->layout->listColumnWidths : $meta->layout->smallListColumnWidths,
                'sort' => $copied ? $meta->layout->listSort : $meta->layout->smallListSort,
                'currencyFields' => array_keys(NumberFields::currencyFieldOf($meta)),
                'hiddenCurrency' => $copied ? $meta->layout->listCurrencyHidden : $meta->layout->smallListCurrencyHidden,
                'links' => ColumnLinks::resolve($meta, $copied ? $meta->layout->listFields : $meta->smallListFields, $copied ? $meta->layout->listLinks : $meta->layout->smallListLinks),
                'copied' => $copied,
                // B048: default GLOBAL (cualquier padre) de mostrar cada
                // boton para esta entidad como hijo - null (ninguna
                // entidad configuro esto todavia) se muestra ya resuelto a
                // "mostrado", igual que Access\Meta\Layout::
                // $smallListShowCreateButton/$smallListShowAttachButton lo
                // resuelven en tiempo de uso (ver EntityDetailPageController::
                // relatedSections()) - el checkbox siempre nace marcado.
                'showCreateButton' => $meta->layout->smallListShowCreateButton ?? true,
                'showAttachButton' => $meta->layout->smallListShowAttachButton ?? true,
                'error' => null,
                'pathLabels' => $this->relatedValues->labelsFor($meta, $shown),
                'relatedCatalog' => $this->relatedCatalog->for($meta),
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_layout_small_list', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $columns = array_values(array_filter(
            $request->request->all('columns'),
            static fn ($name): bool => is_string($name) && $name !== '',
        ));
        $widths = $this->parseWidths($request);
        // 'sort[campo]=asc|desc', en el orden de prioridad en que se marcaron.
        $sort = $request->request->all('sort');
        // B048: checkbox HTML clasico (ausente del POST = destildado) -
        // mismo patron ya establecido para "personalData"/"required" en
        // Schema{Add,Edit}FieldPageController. Siempre explicito (nunca
        // null) desde este formulario: el "sin definir" solo puede quedar
        // en una entidad que nunca paso por esta pantalla.
        $showCreateButton = $request->request->has('showCreateButton');
        $showAttachButton = $request->request->has('showAttachButton');
        $shownCurrency = array_keys($request->request->all('showCurrency'));
        $hiddenCurrency = array_values(array_filter(
            array_keys(NumberFields::currencyFieldOf($meta)),
            static fn (string $name): bool => in_array($name, $columns, true) && !in_array($name, $shownCurrency, true),
        ));

        $linked = array_keys($request->request->all('linkField'));
        $links = [];
        foreach ($columns as $name) {
            $links[$name] = in_array($name, $linked, true);
        }

        try {
            $this->synchronizer->setSmallListColumns($entity, $columns, $widths, $showCreateButton, $showAttachButton, $hiddenCurrency, $links, $sort);

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        } catch (\LogicException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_small_list.html.twig', [
                'meta' => $meta,
                'shown' => $columns,
                'available' => $this->availableFields($meta, $columns),
                'widths' => $widths,
                'sort' => $sort,
                'currencyFields' => array_keys(NumberFields::currencyFieldOf($meta)),
                'hiddenCurrency' => $hiddenCurrency,
                'links' => $links,
                'showCreateButton' => $showCreateButton,
                'showAttachButton' => $showAttachButton,
                'error' => $e->getMessage(),
                'pathLabels' => $this->relatedValues->labelsFor($meta, $columns),
                'relatedCatalog' => $this->relatedCatalog->for($meta),
            ]));
        }
    }

    /**
     * Ver el docblock de SchemaEntityLayoutListPageController::parseWidths() -
     * misma normalización, copiada por el mismo criterio de duplicación
     * que ya rige entre las dos clases (ver el docblock de esta clase).
     *
     * @return array<string, ?string>
     */
    private function parseWidths(Request $request): array
    {
        $widths = [];
        foreach ($request->request->all('widths') as $name => $width) {
            if (!is_string($name) || !is_string($width)) {
                continue;
            }
            $trimmed = trim($width);
            $widths[$name] = $trimmed === '' ? null : $trimmed;
        }

        return $widths;
    }

    /**
     * @param array<int, string> $shown
     * @return array<int, string>
     */
    private function availableFields(EntityMeta $meta, array $shown): array
    {
        $shownNames = array_flip($shown);

        $available = [];
        foreach ($meta->fields as $field) {
            if ($field->visibility === FieldVisibility::Internal || $field->visibility === FieldVisibility::Deprecated) {
                continue;
            }
            if (!isset($shownNames[$field->logicalName])) {
                $available[] = $field->logicalName;
            }
        }

        return $available;
    }
}
