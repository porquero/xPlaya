<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\DetailLayout;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Http\NumberFields;
use Xplaya\Core\Http\RelatedPathCatalog;
use Xplaya\Core\Http\RelatedPathValues;
use Xplaya\Core\Access\Meta\FieldVisibility;

/**
 * GET /admin/schema/entities/{entity}/layout/small-detail (B041, pedido de
 * Cristian: "Agrega otra configuración para layout/smallDetail. Esta es
 * la que se muestra en la vista de la entidad Padre en el modal para
 * crear o editar") - arrastrar campos para organizar el formulario
 * COMPACTO que se usa dentro del modal de crear/editar un hijo desde la
 * vista de un padre (EntityCreatePageController/EntityEditPageController
 * cuando hay parentContext).
 *
 * Copia deliberada de SchemaEntityLayoutDetailPageController - MISMO
 * GridStack, MISMA plantilla base (entity_layout_small_detail.html.twig
 * reusa el JS de app.js sin cambios: data-save-url/data-back-url ya son
 * genéricos, ver ese archivo), solo cambia de dónde lee el árbol inicial
 * ($meta->smallDetailLayout en vez de $meta->detailLayout) y a qué
 * endpoint apunta el guardado (SchemaEntityLayoutSmallDetailSaveController).
 */
#[AsController]
final class SchemaEntityLayoutSmallDetailPageController
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly RelatedPathValues $relatedValues,
        private readonly RelatedPathCatalog $relatedCatalog,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout/small-detail', name: 'xplaya_admin_schema_entity_layout_small_detail', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $meta = $this->entities->get($entity);

        // "Copiar de Detalle": parte del layout de detalle completo como punto
        // de partida. No guarda nada: queda en el editor hasta pulsar Guardar.
        $copied = $request->query->getBoolean('copiar');
        $layout = $copied ? $meta->detailLayout : $meta->smallDetailLayout;

        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_small_detail.html.twig', [
            'meta' => $meta,
            'placedItems' => $this->placedItems($layout, $meta),
            'availableFields' => $this->availableFields($meta, $layout),
            'currencyFields' => array_keys(NumberFields::currencyFieldOf($meta)),
            'copied' => $copied,
            'pathLabels' => $this->relatedValues->labelsFor($meta, $this->relatedValues->layoutPaths($layout)),
            'relatedCatalog' => $this->relatedCatalog->for($meta),
        ]));
    }

    /**
     * Mismo aplanado que SchemaEntityLayoutDetailPageController::placedItems(),
     * sobre $meta->smallDetailLayout en vez de $meta->detailLayout.
     *
     * @return array<int, array{x: int, y: int, w: int, type: string, name: ?string}>
     */
    private function placedItems(DetailLayout $layout, EntityMeta $meta): array
    {
        $items = [];
        $attached = array_values(NumberFields::currencyFieldOf($meta));

        foreach ($layout->rows as $y => $row) {
            $x = 0;
            foreach ($row->cells as $cell) {
                if ($cell->name !== null && in_array($cell->name, $attached, true)) {
                    continue;
                }
                // Los informes del detalle completo no existen en el formulario compacto.
                if (!$cell->isSpacer() && !$cell->isReport()) {
                    $items[] = [
                        'x' => $x,
                        'y' => $y,
                        'w' => $cell->width,
                        'type' => $cell->type,
                        'name' => $cell->name,
                        'showCurrency' => !$cell->hideCurrency,
                        'labelLeft' => $cell->labelLeft,
                    ];
                }
                $x += $cell->width;
            }
        }

        return $items;
    }

    /**
     * @return array<int, string>
     */
    private function availableFields(EntityMeta $meta, DetailLayout $layout): array
    {
        $placedNames = [];
        foreach ($layout->rows as $row) {
            foreach ($row->cells as $cell) {
                if ($cell->name !== null) {
                    $placedNames[$cell->name] = true;
                }
            }
        }

        $attached = array_values(NumberFields::currencyFieldOf($meta));
        $available = [];
        foreach ($meta->fields as $field) {
            if ($field->visibility === FieldVisibility::Internal || $field->visibility === FieldVisibility::Deprecated || in_array($field->logicalName, $attached, true)) {
                continue;
            }
            if (!isset($placedNames[$field->logicalName])) {
                $available[] = $field->logicalName;
            }
        }

        return $available;
    }
}
