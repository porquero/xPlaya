<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\RecordLabel;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type}/picker?q=... - the JSON search this actor's own
 * relation pickers call: a modal to choose one record for a
 * BelongsTo field, or several for a HasMany table. One endpoint for both,
 * since a "pick a record of {type}" search is the same operation either
 * way - what differs is only what the client does with the id afterwards.
 *
 * Thin wrapper over DataAccess::searchLabel() - same ACL as every other
 * read here, nothing new. {id, label, columns} per row: `label` (single
 * string, Layout::listFields[0]) is what a CONFIRMED selection shows
 * afterward (the single-value display input, a chip) - it never changes.
 * `columns` (pedido de Cristian: "usar los mismos campos que se
 * establezcan en su entidad en layout/small-list") is what the SEARCH
 * RESULT ROW itself shows while picking - EntityMeta::$smallListFields
 * (B041), same fallback to listFields[0] that
 * EntityDetailPageController::relatedSections() already uses for the
 * compact table of a child in a parent's detail view. The client never
 * has to know an entity's shape either way.
 *
 * `columnLabels` (pedido de Cristian: "Agrega los labels de los campos
 * como cabecera") va UNA vez en la respuesta, no por fila - son las
 * etiquetas resueltas (Labels::field(), misma convencion que
 * label(targetEntity ~ '.' ~ columnName) en Twig) de esos mismos
 * $columns, en el mismo orden, para que el cliente pinte una cabecera
 * fija arriba de la lista de resultados sin tener que resolver nada el.
 *
 * `columnWidths` (pedido de Cristian, con capturas: ni con columnas
 * iguales - "como grilla" - ni ya siendo CSS grid, la cabecera y los
 * datos quedaban alineados entre sí; EspoCRM resuelve esto con un ancho
 * explícito en % o px por columna) también va UNA vez, mismo orden que
 * $columns/$columnLabels - Access\Meta\Layout::$smallListColumnWidths
 * (configurable en layout/small-list), null para la columna sin ancho
 * guardado. El cliente (backend/assets/app.js) arma el mismo
 * grid-template-columns para la cabecera y cada fila a partir de este
 * array - una columna sin ancho explícito reparte el espacio sobrante
 * proporcionalmente (minmax(0, 1fr)), mismo criterio de siempre.
 *
 * Priority 10, same reason as EntityCreatePageController's /new and
 * SchemaCreateEntityPageController's /entities/new: without it, "picker"
 * would compete with EntityDetailPageController's {id} for this path
 * segment.
 */
#[AsController]
final class EntityPickerSearchController
{
    private const LIMIT = 7;

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Labels $labels,
    ) {
    }

    #[Route(path: '/entities/{type}/picker', name: 'xplaya_entity_picker_search', methods: ['GET'], priority: 10)]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, Request $request): JsonResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $meta = $this->entities->get($type);
        $labelField = $meta->layout->listFields[0] ?? null;

        // Mismo criterio y mismo fallback que
        // EntityDetailPageController::relatedSections() ya usa para la
        // tabla compacta de un hijo: sin ninguna columna configurada en
        // layout/small-list (entidad sin 'name' ni 'description' y sin
        // declarar la suya propia), se cae al mismo listFields[0] de
        // siempre, para no dejar la fila del resultado completamente en
        // blanco.
        $columns = \Xplaya\Core\Access\RelatedPath::withoutPaths($meta->smallListFields);
        if ($columns === []) {
            $columns = $labelField !== null ? [$labelField] : [];
        }

        // Una etiqueta por columna, resuelta una sola vez aca - no por
        // fila - con el mismo Labels::field() que ya usa EntityFormFields
        // para las etiquetas del propio formulario.
        $columnLabels = array_map(
            fn (string $field): string => $this->labels->field($type, $field),
            $columns,
        );

        // Un ancho por columna (o null - sin ancho explícito, reparto
        // proporcional de siempre), mismo orden que $columns/$columnLabels.
        $columnWidths = array_map(
            static fn (string $field): ?string => $meta->layout->smallListColumnWidths[$field] ?? null,
            $columns,
        );

        $term = (string) $request->query->get('q', '');

        // El modal de "Seleccionar registros relacionados" pasa su
        // propio tipo/id (la entidad desde la que se abrió) para que la
        // búsqueda no vuelva a ofrecer lo que la tabla de arriba ya lista.
        // Ausentes en el picker de selección única (BelongsTo) - ahí no
        // aplica, cualquier registro del tipo destino es una opción válida.
        $excludeType = $request->query->get('excludeRelatedToType');
        $excludeId = $request->query->get('excludeRelatedToId');

        // El switch "Solo disponibles" del mismo modal, activado
        // por defecto - más estricto que lo de arriba, deja afuera CUALQUIER
        // fila ya asignada a otro registro de la misma relación, no solo la
        // que apunta a este.
        $onlyUnassigned = $request->query->getBoolean('onlyUnassigned', false);

        // Relación desde la que se elige (entidad dueña + nombre): la regla
        // de selección de esa relación filtra lo que se ofrece.
        $forEntity = $request->query->get('forEntity');
        $forRelation = $request->query->get('forRelation');

        try {
            $result = $this->dataAccess->searchLabel(
                $type,
                $term,
                $actor,
                self::LIMIT,
                is_string($excludeType) && $excludeType !== '' ? $excludeType : null,
                is_string($excludeId) && $excludeId !== '' ? $excludeId : null,
                $onlyUnassigned,
                is_string($forEntity) && $forEntity !== '' ? $forEntity : null,
                is_string($forRelation) && $forRelation !== '' ? $forRelation : null,
            );
        } catch (AccessException) {
            // No read access to $type at all - an empty result, not an
            // error: the modal that called this already knows it is
            // searching $type, so this tells it nothing it did not know.
            return new JsonResponse(['data' => [], 'total' => 0, 'columnLabels' => $columnLabels, 'columnWidths' => $columnWidths]);
        }

        // Una columna que apunta a otro registro (relación o Lista con
        // entidad fuente) muestra su nombre, y una Lista con catálogo su
        // etiqueta; lo que no se pueda resolver cae al valor guardado.
        $cache = [];
        $cellText = function (array $row, string $field) use ($meta, $actor, &$cache): string {
            $raw = $row[$field] ?? null;
            if ($raw === null || $raw === '') {
                return '';
            }
            if (is_bool($raw)) {
                return $raw ? 'Sí' : 'No';
            }

            $value = (string) $raw;
            $target = null;
            foreach ($meta->relations as $relation) {
                if ($relation->type === RelationType::BelongsTo && $relation->name . 'Id' === $field) {
                    $target = $relation->targetEntity;
                    break;
                }
            }

            $definition = $meta->fieldByLogicalName($field);
            if ($target === null && $definition !== null && $definition->type === FieldType::Enum) {
                foreach ($definition->enumOptions as $option) {
                    if ($option->value === $value) {
                        return $option->label;
                    }
                }
                $target = $definition->enumSourceEntity;
            }

            if ($target === null || !$this->entities->has($target)) {
                return $value;
            }

            $key = $target . "\0" . $value;
            if (!array_key_exists($key, $cache)) {
                try {
                    $found = $this->dataAccess->find($target, $value, $actor);
                } catch (AccessException) {
                    $found = null;
                }
                $cache[$key] = $found === null ? $value : RecordLabel::of($this->entities->get($target), $found, $value);
            }

            return $cache[$key];
        };

        // Un rol del sistema no se asigna a nadie: no se ofrece en el buscador.
        $rows = $type === 'Role'
            ? array_values(array_filter($result->rows, static fn (array $row): bool => empty($row['isSynthetic'])))
            : $result->rows;

        $data = array_map(
            static fn (array $row): array => [
                'id' => (string) $row['id'],
                'label' => RecordLabel::of($meta, $row, (string) $row['id']),
                'columns' => array_map(
                    static fn (string $field): string => $cellText($row, $field),
                    $columns,
                ),
            ],
            $rows,
        );

        return new JsonResponse(['data' => $data, 'total' => $result->total, 'columnLabels' => $columnLabels, 'columnWidths' => $columnWidths]);
    }
}
