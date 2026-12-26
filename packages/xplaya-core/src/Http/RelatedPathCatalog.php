<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\RelatedPath;

/**
 * Lo que necesita el selector encadenado de los editores de layout para
 * armar una ruta a un campo de un registro relacionado: por cada entidad
 * alcanzable desde la que se está editando, sus campos y sus relaciones
 * "pertenece a", con etiquetas. Se recorre a lo ancho, así que la primera
 * vez que aparece una entidad es a su menor distancia; las relaciones solo
 * se listan mientras todavía quede un salto permitido (RelatedPath::MAX_HOPS).
 */
final class RelatedPathCatalog
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly Labels $labels,
    ) {
    }

    /**
     * @return array{root: string, entities: array<string, array{relations: list<array{name: string, label: string, target: string}>, fields: list<array{name: string, label: string}>}>}
     */
    public function for(EntityMeta $root): array
    {
        $entities = [];
        $queue = [[$root, 0]];

        while ($queue !== []) {
            [$meta, $depth] = array_shift($queue);
            if (isset($entities[$meta->name])) {
                continue;
            }

            $relations = [];
            if ($depth < RelatedPath::MAX_HOPS) {
                foreach ($meta->relations as $relation) {
                    if ($relation->type !== RelationType::BelongsTo || !$this->entities->has($relation->targetEntity)) {
                        continue;
                    }

                    $relations[] = [
                        'name' => $relation->name,
                        'label' => $this->labels->field($meta->name, $relation->name),
                        'target' => $relation->targetEntity,
                    ];
                    $queue[] = [$this->entities->get($relation->targetEntity), $depth + 1];
                }
            }

            $fields = [];
            foreach ($meta->fields as $field) {
                if ($field->visibility === FieldVisibility::Internal
                    || $field->visibility === FieldVisibility::Deprecated
                    || $field->type === FieldType::File
                    || $field->type === FieldType::Files
                    || $field->type === FieldType::Matrix) {
                    continue;
                }

                $fields[] = ['name' => $field->logicalName, 'label' => $this->labels->field($meta->name, $field->logicalName)];
            }

            $entities[$meta->name] = ['relations' => $relations, 'fields' => $fields];
        }

        return ['root' => $root->name, 'entities' => $entities];
    }
}
