<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * Una ruta hacia un campo de un registro relacionado, escrita como
 * "relacion.relacion.campo" (por ejemplo "productoProveedor.proveedor.name"
 * desde un ítem de cotización): cada segmento salvo el último es una
 * relación "pertenece a" de la entidad en la que se está, y el último es un
 * campo de la entidad a la que se llegó.
 *
 * Una ruta nunca es el nombre de un campo propio: un nombre lógico no lleva
 * punto, así que un punto basta para distinguirlas dentro de las listas de
 * columnas y las celdas de un layout, sin ninguna estructura aparte.
 *
 * Solo sirve para mostrar. Quien la resuelve lo hace siempre por DataAccess,
 * con el actor que mira (si no puede leer el registro o el campo, no ve nada).
 */
final class RelatedPath
{
    /** Saltos de relación permitidos: más allá la lectura se encarece y el nombre se vuelve ilegible. */
    public const MAX_HOPS = 2;

    public static function isPath(string $name): bool
    {
        return str_contains($name, '.');
    }

    /**
     * @param array<int, string> $names
     * @return array<int, string> los nombres que NO son una ruta
     */
    public static function withoutPaths(array $names): array
    {
        return array_values(array_filter($names, static fn (string $name): bool => !self::isPath($name)));
    }

    /**
     * @param array<int, string> $names
     * @return array<int, string> solo las rutas
     */
    public static function onlyPaths(array $names): array
    {
        return array_values(array_filter($names, static fn (string $name): bool => self::isPath($name)));
    }

    /**
     * Recorre la ruta contra el catálogo.
     *
     * @return array{hops: list<RelationDefinition>, metas: list<EntityMeta>, field: FieldDefinition}
     *         metas[i] es la entidad a la que lleva hops[i]; el campo es de la última
     * @throws \LogicException si la ruta no se puede seguir
     */
    public static function trace(string $path, EntityMeta $root, EntityMetaProviderInterface $entities): array
    {
        $segments = explode('.', $path);
        $hopCount = count($segments) - 1;

        if ($hopCount < 1 || $hopCount > self::MAX_HOPS) {
            throw new \LogicException(sprintf('La ruta "%s" debe pasar por 1 o %d relaciones y terminar en un campo.', $path, self::MAX_HOPS));
        }

        foreach ($segments as $segment) {
            if ($segment === '') {
                throw new \LogicException(sprintf('La ruta "%s" tiene un tramo vacío.', $path));
            }
        }

        $current = $root;
        $hops = [];
        $metas = [];

        for ($i = 0; $i < $hopCount; ++$i) {
            $relation = $current->relation($segments[$i]);
            if ($relation === null || $relation->type !== RelationType::BelongsTo) {
                throw new \LogicException(sprintf('"%s" no es una relación "pertenece a" de "%s" (ruta "%s").', $segments[$i], $current->name, $path));
            }
            if (!$entities->has($relation->targetEntity)) {
                throw new \LogicException(sprintf('La entidad "%s" de la ruta "%s" no existe.', $relation->targetEntity, $path));
            }

            $current = $entities->get($relation->targetEntity);
            $hops[] = $relation;
            $metas[] = $current;
        }

        $field = $current->fieldByLogicalName($segments[$hopCount]);
        if ($field === null || $field->visibility === FieldVisibility::Internal || $field->visibility === FieldVisibility::Deprecated) {
            throw new \LogicException(sprintf('"%s" no es un campo disponible de "%s" (ruta "%s").', $segments[$hopCount], $current->name, $path));
        }

        return ['hops' => $hops, 'metas' => $metas, 'field' => $field];
    }

    /** Lo mismo que trace(), pero para quien solo pregunta si la ruta es válida. */
    public static function isValid(string $path, EntityMeta $root, EntityMetaProviderInterface $entities): bool
    {
        try {
            self::trace($path, $root, $entities);
        } catch (\LogicException) {
            return false;
        }

        return true;
    }
}
