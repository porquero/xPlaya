<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;

/**
 * Looks in the text of a template for names that do not exist: a typo such as
 * `registro.totl` prints empty without any error, so the person editing the
 * template would never find out. The check follows `registro` through the
 * relations of the entity, and the variable of every `for` that loops over
 * one of them. It only warns - the template is saved anyway, because a field
 * may be added afterwards - and it never looks inside `registro.raw`.
 */
final class PrintNameChecker
{
    public function __construct(private readonly EntityMetaProviderInterface $entities)
    {
    }

    /**
     * @param list<string> $sources The text of each part of the template.
     * @return list<string> One sentence per unknown name, without repeats.
     */
    public function unknownNames(string $entityName, array $sources): array
    {
        if (!$this->entities->has($entityName)) {
            return [];
        }

        $found = [];
        foreach ($sources as $source) {
            $scopes = ['registro' => $entityName];
            if (preg_match_all('/\{%-?\s*for\s+([A-Za-z_]\w*)\s+in\s+([A-Za-z_][\w.]*)/', $source, $loops, PREG_SET_ORDER) > 0) {
                foreach ($loops as $loop) {
                    $target = $this->entityAt($loop[2], $scopes);
                    if ($target !== null) {
                        $scopes[$loop[1]] = $target;
                    }
                }
            }

            if (preg_match_all('/(?<![\w.])([A-Za-z_]\w*)((?:\.[A-Za-z_]\w*)+)/', $source, $references, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($references as $reference) {
                $unknown = $this->firstUnknown($reference[1], explode('.', ltrim($reference[2], '.')), $scopes);
                if ($unknown !== null) {
                    $found[$unknown] = true;
                }
            }
        }

        return array_keys($found);
    }

    /** @param array<string, string> $scopes */
    private function firstUnknown(string $root, array $segments, array $scopes): ?string
    {
        if (!isset($scopes[$root])) {
            return null;
        }

        $entity = $scopes[$root];
        $path = $root;
        foreach ($segments as $segment) {
            if ($segment === 'id' || $segment === 'raw') {
                return null;
            }
            $meta = $this->entities->get($entity);
            if ($meta->fieldByLogicalName($segment) !== null) {
                return null;
            }
            $relation = $meta->relation($segment);
            if ($relation === null) {
                return sprintf('«%s.%s»: «%s» no es un campo ni una relación de «%s».', $path, $segment, $segment, $entity);
            }
            if (!$this->entities->has($relation->targetEntity)) {
                return null;
            }
            $entity = $relation->targetEntity;
            $path .= '.' . $segment;
        }

        return null;
    }

    /**
     * The entity a path such as `registro.lineas` or `l.producto` ends on,
     * when it ends on a relation.
     *
     * @param array<string, string> $scopes
     */
    private function entityAt(string $path, array $scopes): ?string
    {
        $segments = explode('.', $path);
        $root = array_shift($segments);
        if (!isset($scopes[$root]) || $segments === []) {
            return null;
        }

        $entity = $scopes[$root];
        foreach ($segments as $segment) {
            $relation = $this->entities->get($entity)->relation($segment);
            if ($relation === null || !$this->entities->has($relation->targetEntity)) {
                return null;
            }
            $entity = $relation->targetEntity;
        }

        return $entity;
    }
}
