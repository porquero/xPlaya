<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\ReportGatewayInterface;
use Xplaya\Core\Access\Dashboard\ChartType;
use Xplaya\Core\Access\Dashboard\DateConditions;
use Xplaya\Core\Access\Dashboard\InvalidReportingConfigException;
use Xplaya\Core\Access\Dashboard\Report;
use Xplaya\Core\Access\Dashboard\ReportDefinition;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Query\DateGranularity;
use Xplaya\Core\Access\Query\MeasureFunction;

/**
 * The only way a report gets saved. It checks the shape of the definition
 * against the entity it reports on - fields that exist, numeric fields for a
 * sum or an average, a granularity for a date, what each kind of chart needs -
 * so a report that cannot work is refused when it is saved and not the first
 * time somebody opens a dashboard.
 *
 * It cannot know who will read the report, so whether the viewer may read each
 * field is decided when the report runs.
 *
 * No Symfony imports.
 */
final class ReportAdministrator
{
    public const MAX_NAME_LENGTH = 150;

    public const MAX_MEASURES = 3;

    public const MAX_GROUPS = 50;

    public const MAX_LIST_ROWS = 100;

    public const MAX_LIST_COLUMNS = 8;

    public function __construct(
        private readonly ReportGatewayInterface $reports,
        private readonly EntityMetaProviderInterface $entities,
        private readonly IdGeneratorInterface $ids,
    ) {
    }

    /**
     * @return string The id of the new report.
     * @throws InvalidReportingConfigException Lists every problem found.
     */
    public function create(string $name, string $entityName, ReportDefinition $definition): string
    {
        $report = new Report($this->ids->generate(), trim($name), $entityName, $definition);
        $this->assertValid($report);
        $this->reports->insert($report);

        return $report->id;
    }

    /**
     * The entity never changes: the definition refers to the fields of its entity.
     *
     * @throws \LogicException When there is no such report.
     * @throws InvalidReportingConfigException
     */
    public function update(string $id, string $name, ReportDefinition $definition): void
    {
        $existing = $this->find($id);
        $report = new Report($id, trim($name), $existing->entityName, $definition);
        $this->assertValid($report);
        $this->reports->update($report);
    }

    /** @throws \LogicException */
    public function delete(string $id): void
    {
        $this->find($id);
        $this->reports->delete($id);
    }

    /** @throws \LogicException */
    public function find(string $id): Report
    {
        return $this->reports->find($id) ?? throw new \LogicException(sprintf('No existe el informe "%s".', $id));
    }

    /** @return list<Report> */
    public function all(): array
    {
        return $this->reports->findAll();
    }

    /**
     * The problems of a definition on its own, without a name: what the preview
     * checks before running something that cannot work.
     *
     * @return list<string> Empty when the definition is valid.
     */
    public function definitionIssues(string $entityName, ReportDefinition $definition): array
    {
        if (!$this->entities->has($entityName)) {
            return [sprintf('Entidad: "%s" no existe.', $entityName)];
        }

        return $this->definitionIssuesFor($this->entities->get($entityName), $definition);
    }

    /**
     * The same check against an entity description given by the caller, for a plan
     * that checks a report against an entity it has not created yet.
     *
     * @return list<string> Empty when the definition is valid.
     */
    public function definitionIssuesFor(EntityMeta $meta, ReportDefinition $definition): array
    {
        $issues = [];
        if (!in_array($definition->format, ReportDefinition::FORMATS, true)) {
            $issues[] = sprintf('Formato: debe ser uno de %s.', implode(', ', ReportDefinition::FORMATS));
        }
        foreach ($definition->measureFormats as $alias => $format) {
            if (!in_array($format, ReportDefinition::FORMATS, true)) {
                $issues[] = sprintf('Formato de «%s»: debe ser uno de %s.', $alias, implode(', ', ReportDefinition::FORMATS));
            }
        }
        array_push($issues, ...$this->shapeIssues($definition));
        array_push($issues, ...$this->fieldIssues($meta, $definition));

        return $issues;
    }

    private function assertValid(Report $report): void
    {
        $issues = [];

        if ($report->name === '') {
            $issues[] = 'Nombre: es obligatorio.';
        } elseif (mb_strlen($report->name) > self::MAX_NAME_LENGTH) {
            $issues[] = sprintf('Nombre: máximo %d caracteres.', self::MAX_NAME_LENGTH);
        } else {
            foreach ($this->reports->findAll() as $other) {
                if ($other->id !== $report->id && mb_strtolower($other->name) === mb_strtolower($report->name)) {
                    $issues[] = sprintf('Nombre: ya hay otro informe "%s".', $other->name);
                    break;
                }
            }
        }

        array_push($issues, ...$this->definitionIssues($report->entityName, $report->definition));

        if ($issues !== []) {
            throw new InvalidReportingConfigException($issues);
        }
    }

    /**
     * What the chart itself requires: how many measures, whether there must be
     * a group, whether a series makes sense, the size of the limit.
     *
     * @return list<string>
     */
    private function shapeIssues(ReportDefinition $definition): array
    {
        $issues = [];
        $chart = $definition->chart;

        if ($chart === ChartType::List) {
            if ($definition->measures !== []) {
                $issues[] = 'Medidas: un listado muestra registros, no medidas.';
            }
            if ($definition->groupBy !== null || $definition->seriesBy !== null) {
                $issues[] = 'Agrupación: un listado no se agrupa.';
            }
            if ($definition->limit < 1 || $definition->limit > self::MAX_LIST_ROWS) {
                $issues[] = sprintf('Filas: debe estar entre 1 y %d.', self::MAX_LIST_ROWS);
            }
            if (count($definition->columns) > self::MAX_LIST_COLUMNS) {
                $issues[] = sprintf('Columnas: máximo %d.', self::MAX_LIST_COLUMNS);
            }

            return $issues;
        }

        if ($definition->measures === []) {
            $issues[] = 'Medidas: agrega al menos una.';
        } elseif (count($definition->measures) > self::MAX_MEASURES) {
            $issues[] = sprintf('Medidas: máximo %d.', self::MAX_MEASURES);
        }

        if ($definition->limit < 1 || $definition->limit > self::MAX_GROUPS) {
            $issues[] = sprintf('Máximo de grupos: debe estar entre 1 y %d.', self::MAX_GROUPS);
        }

        if ($chart === ChartType::Kpi) {
            if ($definition->groupBy !== null || $definition->seriesBy !== null) {
                $issues[] = 'Agrupación: un contador es un solo número, sin agrupar.';
            }

            return $issues;
        }

        if ($definition->groupBy === null) {
            $issues[] = 'Agrupar por: este gráfico necesita un campo para agrupar.';
        }

        if ($chart === ChartType::Pie) {
            if (count($definition->measures) > 1) {
                $issues[] = 'Medidas: una torta muestra una sola medida.';
            }
            if ($definition->seriesBy !== null) {
                $issues[] = 'Serie: una torta no tiene series.';
            }
        }

        if ($chart === ChartType::StackedBar && $definition->seriesBy === null) {
            $issues[] = 'Serie: las barras apiladas necesitan un campo de serie.';
        }

        if ($definition->seriesBy !== null && $definition->groupBy === null) {
            $issues[] = 'Serie: necesita también un campo para agrupar.';
        }

        return $issues;
    }

    /**
     * Every field the definition names must exist on the entity, and be used as
     * what it is: a number to be summed, a date to be cut into periods.
     *
     * @return list<string>
     */
    private function fieldIssues(EntityMeta $meta, ReportDefinition $definition): array
    {
        $issues = [];
        $aliases = [];

        foreach ($definition->measures as $position => $measure) {
            $label = sprintf('Medida %d', $position + 1);

            if ($measure->alias === '' || preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $measure->alias) !== 1) {
                $issues[] = sprintf('%s: el nombre debe empezar con letra y usar solo letras, números y guion bajo.', $label);
            } elseif (isset($aliases[$measure->alias])) {
                $issues[] = sprintf('%s: el nombre "%s" está repetido.', $label, $measure->alias);
            }
            $aliases[$measure->alias] = true;

            if ($measure->function === MeasureFunction::AvgMinutes) {
                foreach ([[$measure->fromField, 'la fecha de inicio'], [$measure->field, 'la fecha de término']] as [$name, $what]) {
                    $field = $this->field($meta, $name);
                    if ($field === null) {
                        $issues[] = sprintf('%s: elige %s.', $label, $what);
                    } elseif ($field->type !== FieldType::DateTime && $field->type !== FieldType::Date) {
                        $issues[] = sprintf('%s: "%s" no es un campo de fecha.', $label, $name);
                    }
                }
            }

            if ($measure->function === MeasureFunction::Sum || $measure->function === MeasureFunction::Avg) {
                $field = $this->field($meta, $measure->field);
                if ($field === null) {
                    $issues[] = sprintf('%s: elige el campo numérico.', $label);
                } elseif ($field->type !== FieldType::Int && $field->type !== FieldType::Decimal) {
                    $issues[] = sprintf('%s: "%s" no es un campo numérico.', $label, $measure->field);
                }
            }

            array_push($issues, ...$this->filterIssues($meta, $measure->filters, $label . ', filtro'));
            array_push($issues, ...$this->filterIssues($meta, $measure->denominatorFilters, $label . ', filtro del total'));
            if ($measure->function !== MeasureFunction::Ratio && $measure->denominatorFilters !== []) {
                $issues[] = sprintf('%s: solo una razón tiene filtro del total.', $label);
            }
        }

        array_push($issues, ...$this->filterIssues($meta, $definition->filters, 'Filtro'));
        foreach ($definition->columns as $column) {
            if ($definition->chart !== ChartType::List) {
                $issues[] = 'Columnas: solo un listado las tiene.';
                break;
            }
            if ($this->field($meta, $column) === null) {
                $issues[] = sprintf('Columnas: el campo "%s" no existe.', $column);
            }
        }
        array_push($issues, ...$this->dimensionIssues($meta, 'Agrupar por', $definition->groupBy, $definition->groupGranularity));
        array_push($issues, ...$this->dimensionIssues($meta, 'Serie', $definition->seriesBy, $definition->seriesGranularity));
        array_push($issues, ...$this->levelIssues($meta, $definition));

        if ($definition->periodField !== null) {
            $period = $this->field($meta, $definition->periodField);
            if ($period === null) {
                $issues[] = sprintf('Periodo: el campo "%s" no existe.', $definition->periodField);
            } elseif ($period->type !== FieldType::Date && $period->type !== FieldType::DateTime) {
                $issues[] = sprintf('Periodo: "%s" no es un campo de fecha.', $definition->periodField);
            }
        }

        return $issues;
    }

    /**
     * The field that ties this report to the records of an entity: the key of the
     * single BelongsTo relation the report's entity has towards it (`clienteId`
     * for a report on Venta shown inside a Cliente). Null when there is no such
     * relation, or more than one, because then it would be a guess.
     */
    public function contextFieldFor(Report $report, string $entityName): ?string
    {
        if (!$this->entities->has($report->entityName)) {
            return null;
        }

        $keys = [];
        foreach ($this->entities->get($report->entityName)->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo && $relation->targetEntity === $entityName) {
                $keys[] = $relation->name . 'Id';
            }
        }

        return count($keys) === 1 ? $keys[0] : null;
    }

    /**
     * The entities whose records can show this report, one per relation the
     * report's entity has towards them.
     *
     * @return list<string>
     */
    public function contextEntities(Report $report): array
    {
        if (!$this->entities->has($report->entityName)) {
            return [];
        }

        $names = [];
        foreach ($this->entities->get($report->entityName)->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo && $this->contextFieldFor($report, $relation->targetEntity) !== null) {
                $names[$relation->targetEntity] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<string>
     */
    private function filterIssues(EntityMeta $meta, array $filters, string $label): array
    {
        $issues = [];
        foreach ($filters as $name => $value) {
            $field = $this->field($meta, (string) $name);
            if ($field === null) {
                $issues[] = sprintf('%s: el campo "%s" no existe.', $label, $name);
                continue;
            }
            if ($field->type !== FieldType::Date && $field->type !== FieldType::DateTime) {
                continue;
            }
            foreach ((array) $value as $one) {
                if (DateConditions::parse((string) $one, new \DateTimeImmutable()) === null) {
                    $issues[] = sprintf('%s: "%s" no es una fecha. Escribe dd-mm-aaaa o una de estas: %s.', $label, $one, implode(', ', DateConditions::TOKENS));
                }
            }
        }

        return $issues;
    }

    /** @return list<string> */
    /** @return list<string> */
    private function levelIssues(EntityMeta $meta, ReportDefinition $definition): array
    {
        if ($definition->levels === []) {
            return [];
        }
        if ($definition->groupBy === null) {
            return ['Niveles del desglose: primero elige por qué agrupar.'];
        }
        if (count($definition->levels) > ReportDefinition::MAX_LEVELS) {
            return [sprintf('Niveles del desglose: son %d como máximo.', ReportDefinition::MAX_LEVELS)];
        }

        $issues = [];
        $used = [$definition->groupBy => true];
        foreach ($definition->levels as $position => $level) {
            $label = sprintf('Nivel %d del desglose', $position + 1);
            array_push($issues, ...$this->dimensionIssues($meta, $label, $level->field, $level->granularity));
            if (isset($used[$level->field])) {
                $issues[] = sprintf('%s: "%s" ya se usa en otro nivel.', $label, $level->field);
            }
            $used[$level->field] = true;
        }

        return $issues;
    }

    private function dimensionIssues(EntityMeta $meta, string $label, ?string $name, ?DateGranularity $granularity): array
    {
        if ($name === null) {
            return $granularity === null ? [] : [sprintf('%s: la granularidad necesita un campo.', $label)];
        }

        $field = $this->field($meta, $name);
        if ($field === null) {
            return [sprintf('%s: el campo "%s" no existe.', $label, $name)];
        }

        $isDate = $field->type === FieldType::Date || $field->type === FieldType::DateTime;
        if ($isDate && $granularity === null) {
            return [sprintf('%s: "%s" es una fecha, elige si agrupar por día, semana, mes o año.', $label, $name)];
        }
        if (!$isDate && $granularity !== null) {
            return [sprintf('%s: "%s" no es una fecha, no lleva granularidad.', $label, $name)];
        }

        return [];
    }

    /** A field a report may use: it exists and is neither internal nor retired. */
    private function field(EntityMeta $meta, ?string $name): ?FieldDefinition
    {
        if ($name === null || $name === '') {
            return null;
        }

        $field = $meta->fieldByLogicalName($name);
        if ($field === null || $field->visibility === FieldVisibility::Internal || $field->visibility === FieldVisibility::Deprecated) {
            return null;
        }

        return $field;
    }
}
