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
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Http\NumberFields;
use Xplaya\Core\Http\RelatedPathCatalog;
use Xplaya\Core\Http\RelatedPathValues;

/**
 * GET /admin/schema/entities/{entity}/layout/detail - la pantalla
 * "Detalle" del hub "Layout" (SchemaEntityLayoutHubPageController): arrastrar
 * campos para organizarlos en filas y columnas (grid de 12 unidades,
 * separadores como celda de ancho completo). Antes de que "Layout" se
 * convirtiera en hub (pedido de Cristian, B040) esta era la pantalla que
 * el botón "Layout" del detalle de entidad abría directo - el nombre de
 * clase/ruta cambió, el mecanismo no.
 *
 * El guardado real es SchemaEntityLayoutDetailSaveController, un endpoint
 * JSON aparte - esta pantalla solo arma el estado inicial para que el JS
 * (GridStack) lo pinte.
 *
 * Funciona para cualquier entidad que EntityMetaProviderInterface
 * reconozca - de código o de base, gestionada o no - mismo criterio que
 * SchemaEntityFormulaPageController, porque xplaya_entity_layout es
 * independiente de xplaya_entity_definition.
 */
#[AsController]
final class SchemaEntityLayoutDetailPageController
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly ReportAdministrator $reports,
        private readonly RelatedPathValues $relatedValues,
        private readonly RelatedPathCatalog $relatedCatalog,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout/detail', name: 'xplaya_admin_schema_entity_layout_detail', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $meta = $this->entities->get($entity);

        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_detail.html.twig', [
            'meta' => $meta,
            'placedItems' => $this->placedItems($meta),
            'availableFields' => $this->availableFields($meta),
            'currencyFields' => array_keys(NumberFields::currencyFieldOf($meta)),
            'availableReports' => $this->availableReports($meta),
            'pathLabels' => $this->relatedValues->labelsFor($meta, $this->relatedValues->layoutPaths($meta->detailLayout)),
            'relatedCatalog' => $this->relatedCatalog->for($meta),
        ]));
    }

    /**
     * El árbol ya resuelto (DetailLayout, con el fallback trivial aplicado
     * si hace falta), aplanado a lo que GridStack espera: cada celda es un
     * widget con posición (x, y) y ancho (w) - "y" es directamente el
     * índice de la fila, "x" es la suma de los anchos de las celdas
     * anteriores EN ESA MISMA fila. Un separador es un widget más, sin
     * "name". Un espaciador NUNCA se manda como widget - no tiene nada que
     * arrastrar ni que quitar, es puro hueco - pero su ancho igual suma
     * para que la próxima celda de la fila aparezca en el "x" correcto.
     *
     * @return array<int, array{x: int, y: int, w: int, type: string, name: ?string}>
     */
    private function placedItems(EntityMeta $meta): array
    {
        $items = [];
        // El selector de moneda va pegado a su monto: ya no es una celda propia.
        $attached = array_values(NumberFields::currencyFieldOf($meta));

        foreach ($meta->detailLayout->rows as $y => $row) {
            $x = 0;
            foreach ($row->cells as $cell) {
                if ($cell->name !== null && in_array($cell->name, $attached, true)) {
                    continue;
                }
                if (!$cell->isSpacer()) {
                    $items[] = [
                        'x' => $x,
                        'y' => $y,
                        'w' => $cell->width,
                        'type' => $cell->type,
                        'name' => $cell->name,
                        'showCurrency' => !$cell->hideCurrency,
                        'labelLeft' => $cell->labelLeft,
                    ] + ($cell->isReport() ? ['reportName' => $this->reportName((string) $cell->name)] : []);
                }
                $x += $cell->width;
            }
        }

        return $items;
    }

    /** El nombre de un informe ya colocado; si ya no existe, un texto que lo avisa. */
    private function reportName(string $reportId): string
    {
        try {
            return $this->reports->find($reportId)->name;
        } catch (\LogicException) {
            return '(informe borrado)';
        }
    }

    /**
     * Informes que se pueden dibujar dentro de un registro de esta entidad (los
     * de una entidad con una relación hacia ella) y todavía no están en el árbol.
     *
     * @return array<int, array{id: string, name: string}>
     */
    private function availableReports(EntityMeta $meta): array
    {
        $placed = [];
        foreach ($meta->detailLayout->rows as $row) {
            foreach ($row->cells as $cell) {
                if ($cell->isReport() && $cell->name !== null) {
                    $placed[$cell->name] = true;
                }
            }
        }

        $available = [];
        foreach ($this->reports->all() as $report) {
            if (!isset($placed[$report->id]) && $this->reports->contextFieldFor($report, $meta->name) !== null) {
                $available[] = ['id' => $report->id, 'name' => $report->name];
            }
        }

        return $available;
    }

    /**
     * Campos de la entidad que todavía no están en el árbol - para la
     * columna "Campos disponibles" del editor. Internal/Deprecated quedan
     * afuera: un campo como User.passwordHash nunca tiene nada que hacer
     * en una pantalla de detalle, colocado o no.
     *
     * @return array<int, string>
     */
    private function availableFields(EntityMeta $meta): array
    {
        $placedNames = [];
        foreach ($meta->detailLayout->rows as $row) {
            foreach ($row->cells as $cell) {
                if ($cell->name !== null) {
                    $placedNames[$cell->name] = true;
                }
            }
        }

        $attached = array_values(NumberFields::currencyFieldOf($meta));

        $available = [];
        foreach ($meta->fields as $field) {
            if ($field->visibility === FieldVisibility::Internal || $field->visibility === FieldVisibility::Deprecated) {
                continue;
            }
            if (in_array($field->logicalName, $attached, true)) {
                continue;
            }
            if (!isset($placedNames[$field->logicalName])) {
                $available[] = $field->logicalName;
            }
        }

        return $available;
    }
}
