<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\UserContext;

/**
 * The record a polymorphic parent relation (a type column plus an id column,
 * like a task's parent) points at: which types a form offers and the name of
 * the record currently chosen.
 */
final class ParentLinkOptions
{
    /** Entities of the system itself: nothing hangs from them. */
    private const NOT_A_PARENT = ['User', 'Team', 'Role', 'Label', 'RecordActivity', 'Moneda', 'Parameter'];

    /** Whether records of this entity can be somebody's parent. */
    public static function accepts(string $entityType): bool
    {
        return !in_array($entityType, self::NOT_A_PARENT, true);
    }

    /**
     * Entities the actor can read, plus the current ones so that saving an
     * untouched record never drops its parent type.
     *
     * @param array<string, mixed> $values
     * @return array<int, array{value: string, label: string}>
     */
    public static function types(EntityMeta $meta, array $values, EntityMetaProviderInterface $entities, DataAccessInterface $dataAccess, Labels $labels, UserContext $actor): array
    {
        $current = [];
        foreach (self::relationNames($meta) as $name) {
            $current[] = (string) ($values[$name . 'Type'] ?? '');
        }
        if (self::relationNames($meta) === []) {
            return [];
        }

        $options = [];
        foreach ($entities->all() as $candidate) {
            $offered = !in_array($candidate->name, self::NOT_A_PARENT, true) && $dataAccess->canReadAny($candidate->name, $actor);
            if ($offered || in_array($candidate->name, $current, true)) {
                $options[] = ['value' => $candidate->name, 'label' => $labels->entity($candidate->name)];
            }
        }
        usort($options, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $options;
    }

    /**
     * Id field => name of the record it points at, only for parents the actor can read.
     *
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    public static function labels(EntityMeta $meta, array $values, EntityMetaProviderInterface $entities, DataAccessInterface $dataAccess, UserContext $actor): array
    {
        $labels = [];
        foreach (self::relationNames($meta) as $name) {
            $type = (string) ($values[$name . 'Type'] ?? '');
            $id = (string) ($values[$name . 'Id'] ?? '');
            if ($type === '' || $id === '' || !$entities->has($type)) {
                continue;
            }
            try {
                $row = $dataAccess->find($type, $id, $actor);
            } catch (AccessException) {
                continue;
            }
            if ($row !== null) {
                $labels[$name . 'Id'] = RecordLabel::of($entities->get($type), $row, $id);
            }
        }

        return $labels;
    }

    /** @return array<int, string> */
    public static function relationNames(EntityMeta $meta): array
    {
        $names = [];
        foreach ($meta->relations as $relation) {
            if ($relation->type === RelationType::LinkParent) {
                $names[] = $relation->name;
            }
        }

        return $names;
    }
}
