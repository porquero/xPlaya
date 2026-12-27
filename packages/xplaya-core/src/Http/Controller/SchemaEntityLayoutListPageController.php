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
 * GET/POST /admin/schema/entities/{entity}/layout/list - la pantalla
 * "Lista" del hub "Layout" (SchemaEntityLayoutHubPageController, B040):
 * qué campos muestra la vista LISTA de esta entidad, y en qué orden -
 * independiente de la pantalla "Detalle" del mismo hub (esa es el layout
 * de detalle/formulario, SchemaEntityLayoutDetailPageController) y de
 * xplaya_entity_definition, porque xplaya_entity_list_layout es una tabla
 * propia (ver el docblock de ListLayoutGatewayInterface). Antes de que
 * "Layout" se convirtiera en hub (pedido de Cristian) esta pantalla vivía
 * en su propia ruta de nivel superior (`.../list-columns`) con acceso
 * directo desde el detalle de entidad - el nombre de clase/ruta cambió
 * para agruparla bajo "Layout", el mecanismo no.
 *
 * Un solo controlador GET+POST, form plano + redirect - no JSON como el
 * par Detalle/DetalleGuardar, porque acá no hay nada tan rico que perder
 * entre POSTs (ni grid, ni filas): un array plano de nombres de campo
 * alcanza y sobra, mismo criterio que SchemaFieldEnumValuesPageController.
 * Único agregado (pedido de Cristian, con capturas: la cabecera y los
 * datos del picker de registros relacionados no quedaban alineados en
 * columnas iguales, ni con CSS grid - EspoCRM resuelve esto con un ancho
 * explícito en % o px por columna) - un segundo array plano `widths`,
 * nombre de campo => ancho CSS, ver SchemaSynchronizer::setListColumns().
 *
 * Toda la validación real (nombres de campo conocidos, sin repetidos,
 * formato de los anchos) vive en SchemaSynchronizer::setListColumns() -
 * este controlador solo arma el estado para la plantilla y traduce su
 * LogicException a un mensaje de error re-renderizado en la misma
 * pantalla, sin perder la selección que el administrador acababa de
 * enviar.
 */
#[AsController]
final class SchemaEntityLayoutListPageController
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

    #[Route(path: '/admin/schema/entities/{entity}/layout/list', name: 'xplaya_admin_schema_entity_layout_list', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $meta = $this->entities->get($entity);

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_list.html.twig', [
                'meta' => $meta,
                'shown' => $meta->layout->listFields,
                'available' => $this->availableFields($meta, $meta->layout->listFields),
                'widths' => $meta->layout->listColumnWidths,
                'sort' => $meta->layout->listSort,
                'currencyFields' => array_keys(NumberFields::currencyFieldOf($meta)),
                'hiddenCurrency' => $meta->layout->listCurrencyHidden,
                'links' => ColumnLinks::resolve($meta, $meta->layout->listFields, $meta->layout->listLinks),
                'error' => null,
                'pathLabels' => $this->relatedValues->labelsFor($meta, $meta->layout->listFields),
                'relatedCatalog' => $this->relatedCatalog->for($meta),
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_layout_list', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $columns = array_values(array_filter(
            $request->request->all('columns'),
            static fn ($name): bool => is_string($name) && $name !== '',
        ));
        $widths = $this->parseWidths($request);
        // 'sort[campo]=asc|desc', en el orden de prioridad en que se marcaron.
        $sort = $request->request->all('sort');
        // Un monto con su casilla de selector sin marcar usa la moneda del sistema.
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
            $this->synchronizer->setListColumns($entity, $columns, $widths, $hiddenCurrency, $links, $sort);

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        } catch (\LogicException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_list.html.twig', [
                'meta' => $meta,
                'shown' => $columns,
                'available' => $this->availableFields($meta, $columns),
                'widths' => $widths,
                'sort' => $sort,
                'currencyFields' => array_keys(NumberFields::currencyFieldOf($meta)),
                'hiddenCurrency' => $hiddenCurrency,
                'links' => $links,
                'error' => $e->getMessage(),
                'pathLabels' => $this->relatedValues->labelsFor($meta, $columns),
                'relatedCatalog' => $this->relatedCatalog->for($meta),
            ]));
        }
    }

    /**
     * Lee el segundo array plano `widths[nombreDeCampo]` del POST (ver el
     * docblock de la clase) - una cadena vacía o en blanco se normaliza a
     * null acá mismo (SchemaSynchronizer::assertValidColumnWidths() trata
     * null igual que ausente: sin ancho explícito, reparto proporcional),
     * para que el formulario pueda mandar un input vacío sin que eso
     * cuente como un ancho inválido.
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
     * Campos de la entidad que no están en $shown - para la columna
     * "Campos disponibles" del editor. Internal/Deprecated quedan afuera,
     * mismo criterio que SchemaEntityLayoutDetailPageController::availableFields():
     * un campo como User.passwordHash nunca tiene nada que hacer en una
     * lista, elegido o no.
     *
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
