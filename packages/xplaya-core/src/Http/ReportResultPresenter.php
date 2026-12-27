<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\UserContext;

/**
 * Makes the data of a report readable by a person: the groups of a chart and
 * the cells of a list carry the text of a list value or of a related record
 * instead of its stored code or id, and the columns of a list carry the label
 * of their field. Each value is looked up once, with the viewer's own
 * permissions; what cannot be resolved stays as it was stored.
 */
final class ReportResultPresenter
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly DataAccessInterface $dataAccess,
        private readonly Labels $labels,
    ) {
    }

    /**
     * @param array<string, mixed> $result As returned by the report runner.
     * @return array<string, mixed> The same data plus `groupLabel`/`seriesLabel` on each group,
     *         or `columnLabels` and resolved `rows` on a list.
     */
    public function present(array $result, UserContext $actor): array
    {
        $entity = (string) ($result['entity'] ?? '');
        if ($entity === '' || !$this->entities->has($entity)) {
            return $result;
        }

        $meta = $this->entities->get($entity);
        $cache = [];

        if (($result['chart'] ?? '') === 'list') {
            $result['columnLabels'] = [];
            foreach ((array) ($result['columns'] ?? []) as $column) {
                $result['columnLabels'][$column] = $this->labels->field($entity, (string) $column);
            }
            if ($entity === 'RecordActivity') {
                [$result['rows'], $result['cellLinks']] = $this->withActivityRecords($result['rows'], $actor);
            }
            foreach ($result['rows'] as $index => $row) {
                foreach ($row as $field => $value) {
                    $result['rows'][$index][$field] = $this->labelOf($meta, (string) $field, $value, $actor, $cache);
                }
            }

            return $result;
        }

        $groupField = $result['groupField'] ?? null;
        $seriesField = $result['seriesField'] ?? null;
        foreach ((array) ($result['groups'] ?? []) as $index => $group) {
            $result['groups'][$index]['groupLabel'] = is_string($groupField) && $group['group'] !== null
                ? $this->labelOf($meta, $groupField, $group['group'], $actor, $cache)
                : $group['group'];
            $result['groups'][$index]['seriesLabel'] = is_string($seriesField) && $group['series'] !== null
                ? $this->labelOf($meta, $seriesField, $group['series'], $actor, $cache)
                : $group['series'];
            // A list value with its own color keeps it in the chart.
            $result['groups'][$index]['groupColor'] = is_string($groupField) ? $this->colorOf($meta, $groupField, $group['group']) : null;
            $result['groups'][$index]['seriesColor'] = is_string($seriesField) ? $this->colorOf($meta, $seriesField, $group['series']) : null;
        }

        return $result;
    }

    /**
     * In a list of activity, the record each entry is about: its name instead of
     * its id, and a link to it when the viewer can read it. A record that cannot
     * be read (or no longer exists) keeps its id and gets no link.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, string>>} The rows and, per row index, the link of each cell that has one.
     */
    private function withActivityRecords(array $rows, UserContext $actor): array
    {
        $found = [];
        $links = [];
        foreach ($rows as $index => $row) {
            $type = $row['parentType'] ?? null;
            $id = $row['parentId'] ?? null;
            if (!is_string($type) || !is_string($id) || $id === '' || !$this->entities->has($type)) {
                continue;
            }

            $key = $type . '#' . $id;
            if (!array_key_exists($key, $found)) {
                $found[$key] = $this->recordLabel($type, $id, $actor);
            }
            if ($found[$key] !== null) {
                $rows[$index]['parentId'] = $found[$key];
                $links[$index] = ['parentId' => '/entities/' . rawurlencode($type) . '/' . rawurlencode($id)];
            }
        }

        return [$rows, $links];
    }

    /**
     * @param array<string, string> $cache
     */
    private function labelOf(EntityMeta $meta, string $field, mixed $value, UserContext $actor, array &$cache): mixed
    {
        if ($value === null || $value === '' || !is_scalar($value)) {
            return $value;
        }

        $key = $field . "\0" . $value;
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        return $cache[$key] = $this->resolve($meta, $field, (string) $value, $actor) ?? $value;
    }

    private function resolve(EntityMeta $meta, string $field, string $value, UserContext $actor): ?string
    {
        // The history names the entity of a record by its logical name; people read its label.
        if ($meta->name === 'RecordActivity' && $field === 'parentType') {
            return $this->labels->entity($value);
        }

        $definition = $meta->fieldByLogicalName($field);

        if ($definition !== null && $definition->type === FieldType::Enum) {
            foreach ($definition->enumOptions as $option) {
                if ($option->value === $value) {
                    return $option->label;
                }
            }

            return $definition->enumSourceEntity !== null ? $this->recordLabel($definition->enumSourceEntity, $value, $actor) : null;
        }

        $target = ColumnLinks::relationFields($meta)[$field] ?? null;

        return $target === null ? null : $this->recordLabel($target, $value, $actor);
    }

    private function colorOf(EntityMeta $meta, string $field, mixed $value): ?string
    {
        foreach ($meta->fieldByLogicalName($field)?->enumOptions ?? [] as $option) {
            if ($option->value === $value) {
                return $option->color;
            }
        }

        return null;
    }

    private function recordLabel(string $entity, string $id, UserContext $actor): ?string
    {
        if (!$this->entities->has($entity)) {
            return null;
        }

        try {
            $row = $this->dataAccess->find($entity, $id, $actor);
        } catch (AccessException) {
            return null;
        }

        return $row === null ? null : RecordLabel::of($this->entities->get($entity), $row, $id);
    }
}
