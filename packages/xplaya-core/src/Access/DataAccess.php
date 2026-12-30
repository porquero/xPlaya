<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\ChangeKind;
use Xplaya\Core\Access\Automation\RecordChange;
use Xplaya\Core\Access\Automation\ValueComparator;
use Xplaya\Core\Access\Meta\DependencyEffect;
use Xplaya\Core\Access\Contract\ActivityRecorderInterface;
use Xplaya\Core\Access\Contract\AutomationEngineInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\NumericAdjusterInterface;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Contract\ExpressionEvaluatorInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\FieldSecurityInterface;
use Xplaya\Core\Access\Contract\FieldSequenceGatewayInterface;
use Xplaya\Core\Access\Contract\FormulaEvaluatorInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\PermissionGatewayInterface;
use Xplaya\Core\Access\Contract\RecordLockGatewayInterface;
use Xplaya\Core\Access\Contract\ScopeResolverInterface;
use Xplaya\Core\Access\Exception\ConditionalRequiredFieldException;
use Xplaya\Core\Access\Exception\RelationLinkNotAppliedException;
use Xplaya\Core\Access\Exception\SelectionRuleException;
use Xplaya\Core\Access\Selection\SelectionRuleCompiler;
use Xplaya\Core\Access\Selection\SelectionRules;
use Xplaya\Core\Access\Exception\InvalidActionResponseException;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Exception\TrialLimitException;
use Xplaya\Core\Access\Trial\TrialMode;
use Xplaya\Core\Access\Exception\AssignmentNotAllowedException;
use Xplaya\Core\Access\Exception\DuplicateAutonumberException;
use Xplaya\Core\Access\Exception\FieldNotAllowedException;
use Xplaya\Core\Access\Exception\InvalidFieldValueException;
use Xplaya\Core\Access\Exception\ProtectedRecordException;
use Xplaya\Core\Access\Exception\RecordLockedException;
use Xplaya\Core\Access\Exception\RelationLockedException;
use Xplaya\Core\Access\Exception\TeamOutOfScopeException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldDependency;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\JunctionNaming;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Permission\GlobalPermissionValue;
use Xplaya\Core\Access\Query\AggregateCriteria;
use Xplaya\Core\Access\Query\AggregateMeasure;
use Xplaya\Core\Access\Query\AggregateResult;
use Xplaya\Core\Access\Query\AggregateRow;
use Xplaya\Core\Access\Query\DateGranularity;
use Xplaya\Core\Access\Query\MeasureFunction;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\Query\QueryFragment;
use Xplaya\Core\Access\Query\ResultCollection;
use Xplaya\Core\Access\Query\ScopePredicate;
use Xplaya\Core\Access\UserContext;

/**
 * The single entry point to every read and write of the business entities.
 * Nothing else in the system holds a database handle - that is
 * enforced at container compile time by ConnectionIsolationPass, not by
 * convention.
 *
 * The order of operations is the whole point and never varies:
 *
 *   1. resolve the row scope for (actor, entity, action)  -> ScopeResolver
 *   2. if there is no access at all, stop before querying anything
 *   3. run the query with that predicate ANDed onto it, never optional
 *   4. for EACH returned row, work out which of the actor's roles actually
 *      reach THAT row, and compute the field mask from only those roles
 *   5. translate columns to logical names on the way out
 *
 * Step 4 is the one that looks like a detail and is not: computing the mask
 * from the actor's full role list instead leaks a field across records, and
 * there is a test that proves the difference.
 *
 * The `teams` pseudo-field: assigning a record to teams is accepted in the
 * create/update payload under the key "teams". It is governed by the scope
 * rule rather than by role_permission_field - an actor whose access level
 * for the action is not 'all' may only assign teams they belong to. Making
 * it a real securable field would mean inventing a
 * FieldDefinition with no column behind it, which would corrupt the field
 * model for no gain: the subset rule is the binding constraint either way.
 */
final class DataAccess implements DataAccessInterface, NumericAdjusterInterface
{
    private const TEAMS_KEY = 'teams';

    /**
     * Logical name of the link field a relation panel is writing right now.
     * A "show" dependency only governs how the record's own form looks, so it
     * must not discard a link made from the other side of the relation.
     */
    private ?string $linkFieldBeingWritten = null;

    /** Hard ceiling on the rows one aggregate query may return (date axes, series). */
    private const AGGREGATE_ROW_CAP = 5000;

    /** How many taken folios in a row the counter may skip before giving up. */
    private const MAX_AUTONUMBER_ATTEMPTS = 1000;

    public function __construct(
        private readonly EntityGatewayInterface $gateway,
        private readonly ScopeResolverInterface $scopeResolver,
        private readonly FieldSecurityInterface $fieldSecurity,
        private readonly PermissionGatewayInterface $permissions,
        private readonly EntityMetaProviderInterface $entities,
        private readonly RowMapper $mapper,
        private readonly GlobalPermissionResolver $globalPermissions,
        private readonly IdGeneratorInterface $ids,
        private readonly FormulaEvaluatorInterface $formulas,
        private readonly TableNaming $naming = new TableNaming(),
        private readonly ?AutomationEngineInterface $automation = null,
        private readonly ?ExpressionEvaluatorInterface $expressions = null,
        private readonly FieldDependencyEvaluator $dependencyEvaluator = new FieldDependencyEvaluator(),
        private readonly ?ActivityRecorderInterface $activity = null,
        private readonly ?RecordLockGatewayInterface $locks = null,
        private readonly ?FileReferenceGuard $files = null,
        private readonly ?SelectionRules $selectionRules = null,
        private readonly SelectionRuleCompiler $selectionCompiler = new SelectionRuleCompiler(),
        private readonly ?FieldSequenceGatewayInterface $sequences = null,
        private readonly ?TrialMode $trial = null,
    ) {
    }

    public function find(string $entityType, string $id, UserContext $actor): ?array
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Read);

        $row = $this->gateway->fetchRow($meta->table, $id, $predicate->where);
        if ($row === null) {
            return null;
        }

        return $this->maskRow($meta, $row, $actor, Action::Read);
    }

    public function list(string $entityType, QueryCriteria $criteria, UserContext $actor): ResultCollection
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Read);

        // Filters and sorts are translated against what this actor may
        // read: filtering by a masked field would leak its values through
        // the shape of the result set.
        $readableForFilters = $this->fieldSecurity->readableFields($predicate->contributingRoleIds, $entityType);
        if ($predicate->fullAccess) {
            $readableForFilters = $this->fieldSecurity->readableFields($this->rolesGrantingFullAccess($predicate), $entityType);
        }

        $filters = [];
        foreach ($criteria->filters as $logicalName => $value) {
            $filters[$this->mapper->columnForReadableField($meta, (string) $logicalName, $readableForFilters)] = $value;
        }

        $orderBy = [];
        foreach ($criteria->orderBy as $logicalName => $direction) {
            $orderBy[$this->mapper->columnForReadableField($meta, (string) $logicalName, $readableForFilters)] = $direction;
        }

        $searchColumns = $this->buildSearchColumns($meta, $criteria->search, $readableForFilters);

        $rows = $this->gateway->fetchRows(
            $meta->table,
            $predicate->where,
            $filters,
            $orderBy,
            $criteria->limit,
            $criteria->offset,
            $searchColumns,
            $criteria->search,
        );

        $total = $this->gateway->countRows($meta->table, $predicate->where, $filters, $searchColumns, $criteria->search);

        return new ResultCollection($this->maskRows($meta, $rows, $actor, Action::Read), $total);
    }

    public function listBehind(string $entityType, AggregateCriteria $criteria, int $limit, int $offset, UserContext $actor): ResultCollection
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Read);

        $readable = $this->fieldSecurity->readableFields($predicate->contributingRoleIds, $entityType);
        if ($predicate->fullAccess) {
            $readable = $this->fieldSecurity->readableFields($this->rolesGrantingFullAccess($predicate), $entityType);
        }

        $filters = $this->aggregateFilters($meta, $criteria->filters, $readable);
        $buckets = [];
        foreach ($criteria->buckets as $bucket) {
            $spec = $this->aggregateDimension($meta, $bucket->field, $bucket->granularity, $readable);
            $buckets[] = ['column' => $spec['column'], 'format' => $spec['format'], 'value' => $bucket->value];
        }
        $period = $this->aggregatePeriod($meta, $criteria, $readable);

        $rows = $this->gateway->fetchRows($meta->table, $predicate->where, $filters, [], $limit, $offset, [], null, $period, $buckets);
        $total = $this->gateway->countRows($meta->table, $predicate->where, $filters, [], null, $period, $buckets);

        return new ResultCollection($this->maskRows($meta, $rows, $actor, Action::Read), $total);
    }

    public function aggregate(string $entityType, AggregateCriteria $criteria, UserContext $actor): AggregateResult
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Read);

        // Same rule as list(): only fields this actor can read may be grouped,
        // filtered or measured, or the numbers would reveal masked values.
        $readable = $this->fieldSecurity->readableFields($predicate->contributingRoleIds, $entityType);
        if ($predicate->fullAccess) {
            $readable = $this->fieldSecurity->readableFields($this->rolesGrantingFullAccess($predicate), $entityType);
        }

        if ($criteria->measures === []) {
            throw new \InvalidArgumentException('An aggregate needs at least one measure.');
        }

        $filters = $this->aggregateFilters($meta, $criteria->filters, $readable);
        $buckets = [];
        foreach ($criteria->buckets as $bucket) {
            $spec = $this->aggregateDimension($meta, $bucket->field, $bucket->granularity, $readable);
            $buckets[] = ['column' => $spec['column'], 'format' => $spec['format'], 'value' => $bucket->value];
        }
        $period = $this->aggregatePeriod($meta, $criteria, $readable);
        $group = $this->aggregateDimension($meta, $criteria->groupBy, $criteria->groupGranularity, $readable);
        $series = $this->aggregateDimension($meta, $criteria->seriesBy, $criteria->seriesGranularity, $readable);
        $measures = $this->aggregateMeasures($meta, $criteria->measures, $readable);
        $aliases = array_map(static fn (AggregateMeasure $m): string => $m->alias, $criteria->measures);

        $run = function (?array $groupSpec, ?array $seriesSpec, ?array $groupFilter, int $limit) use ($meta, $predicate, $filters, $period, $measures, $buckets, $criteria): array {
            return $this->gateway->aggregateRows($meta->table, $predicate->where, $filters, $period, $groupSpec, $seriesSpec, $measures, $groupFilter, $limit, $buckets, $criteria->excludeId);
        };

        $totalsRow = $run(null, null, null, 0)[0] ?? [];
        $totals = $this->aggregateValues($totalsRow, $measures, $aliases);

        if ($group === null && $series === null) {
            return new AggregateResult([new AggregateRow(null, null, $totals)], $totals);
        }

        $rows = [];

        if ($group === null) {
            foreach ($run(null, $series, null, self::AGGREGATE_ROW_CAP) as $raw) {
                $rows[] = new AggregateRow(null, (string) $raw['s'], $this->aggregateValues($raw, $measures, $aliases));
            }

            return new AggregateResult($rows, $totals);
        }

        // A date axis keeps every bucket, in time order; any other dimension
        // keeps its biggest groups and gathers the rest into "others".
        $isDateAxis = $group['format'] !== null;
        $maxGroups = max(1, $criteria->maxGroups);

        $groupRows = $run($group, null, null, $isDateAxis ? self::AGGREGATE_ROW_CAP : $maxGroups + 1);
        $overflow = !$isDateAxis && count($groupRows) > $maxGroups;
        $groupRows = $overflow ? array_slice($groupRows, 0, $maxGroups) : $groupRows;
        $keys = array_map(static fn (array $raw): string => (string) $raw['g'], $groupRows);

        if ($series === null) {
            foreach ($groupRows as $raw) {
                $rows[] = new AggregateRow((string) $raw['g'], null, $this->aggregateValues($raw, $measures, $aliases));
            }
        } else {
            $inKeys = $isDateAxis ? null : ['column' => $group['column'], 'format' => $group['format'], 'mode' => 'in', 'values' => $keys];
            foreach ($run($group, $series, $inKeys, self::AGGREGATE_ROW_CAP) as $raw) {
                $rows[] = new AggregateRow((string) $raw['g'], (string) $raw['s'], $this->aggregateValues($raw, $measures, $aliases));
            }
        }

        if ($overflow) {
            $notKeys = ['column' => $group['column'], 'format' => $group['format'], 'mode' => 'notIn', 'values' => $keys];
            foreach ($run(null, $series, $notKeys, self::AGGREGATE_ROW_CAP) as $raw) {
                $rows[] = new AggregateRow(null, $series === null ? null : (string) $raw['s'], $this->aggregateValues($raw, $measures, $aliases), true);
            }
        }

        return new AggregateResult($rows, $totals);
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<int, string> $readable
     * @return array<string, mixed> Column => value
     */
    private function aggregateFilters(EntityMeta $meta, array $filters, array $readable): array
    {
        $columns = [];
        foreach ($filters as $logicalName => $value) {
            $columns[$this->mapper->columnForReadableField($meta, (string) $logicalName, $readable)] = $value;
        }

        return $columns;
    }

    /**
     * @param array<int, string> $readable
     * @return array{column: string, from: ?string, to: ?string}|null
     */
    private function aggregatePeriod(EntityMeta $meta, AggregateCriteria $criteria, array $readable): ?array
    {
        if ($criteria->periodField === null) {
            return null;
        }

        $column = $this->aggregateDateColumn($meta, $criteria->periodField, $readable);

        foreach ([$criteria->periodFrom, $criteria->periodTo] as $day) {
            if ($day !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) {
                throw new \InvalidArgumentException(sprintf('"%s" is not a date in Y-m-d format.', $day));
            }
        }

        return ['column' => $column, 'from' => $criteria->periodFrom, 'to' => $criteria->periodTo];
    }

    /**
     * @param array<int, string> $readable
     */
    private function aggregateDateColumn(EntityMeta $meta, string $logicalName, array $readable): string
    {
        $column = $this->mapper->columnForReadableField($meta, $logicalName, $readable);
        $type = $meta->fieldByLogicalName($logicalName)?->type;

        if ($type !== FieldType::Date && $type !== FieldType::DateTime) {
            throw new \InvalidArgumentException(sprintf("Field '%s' is not a date field.", $logicalName));
        }

        return $column;
    }

    /**
     * @param array<int, string> $readable
     * @return array{column: string, format: ?string}|null
     */
    private function aggregateDimension(EntityMeta $meta, ?string $logicalName, ?DateGranularity $granularity, array $readable): ?array
    {
        if ($logicalName === null) {
            return null;
        }

        $column = $this->mapper->columnForReadableField($meta, $logicalName, $readable);
        $type = $meta->fieldByLogicalName($logicalName)?->type;
        $isDate = $type === FieldType::Date || $type === FieldType::DateTime;

        if ($isDate && $granularity === null) {
            throw new \InvalidArgumentException(sprintf("Grouping by the date field '%s' needs a granularity.", $logicalName));
        }

        if (!$isDate && $granularity !== null) {
            throw new \InvalidArgumentException(sprintf("Field '%s' is not a date field, so it has no granularity.", $logicalName));
        }

        return ['column' => $column, 'format' => $granularity?->sqlFormat()];
    }

    /**
     * @param list<AggregateMeasure> $measures
     * @param array<int, string> $readable
     * @return list<array{alias: string, function: string, column: ?string, filters: array<string, mixed>, denominatorFilters: array<string, mixed>}>
     */
    private function aggregateMeasures(EntityMeta $meta, array $measures, array $readable): array
    {
        $specs = [];
        $seen = [];

        foreach ($measures as $measure) {
            if ($measure->alias === '' || isset($seen[$measure->alias])) {
                throw new \InvalidArgumentException(sprintf("Measure alias '%s' is empty or repeated.", $measure->alias));
            }
            $seen[$measure->alias] = true;

            $column = null;
            $fromColumn = null;
            if ($measure->function === MeasureFunction::AvgMinutes) {
                if ($measure->field === null || $measure->fromField === null) {
                    throw new \InvalidArgumentException(sprintf("Measure '%s' needs a start and an end date field.", $measure->alias));
                }

                foreach ([$measure->fromField, $measure->field] as $name) {
                    $type = $meta->fieldByLogicalName($name)?->type;
                    if ($type !== FieldType::DateTime && $type !== FieldType::Date) {
                        throw new \InvalidArgumentException(sprintf("Field '%s' is not a date.", $name));
                    }
                }
                $fromColumn = $this->mapper->columnForReadableField($meta, $measure->fromField, $readable);
                $column = $this->mapper->columnForReadableField($meta, $measure->field, $readable);
            }

            if ($measure->function === MeasureFunction::Sum || $measure->function === MeasureFunction::Avg) {
                if ($measure->field === null) {
                    throw new \InvalidArgumentException(sprintf("Measure '%s' needs a numeric field.", $measure->alias));
                }

                $column = $this->mapper->columnForReadableField($meta, $measure->field, $readable);
                $type = $meta->fieldByLogicalName($measure->field)?->type;
                if ($type !== FieldType::Int && $type !== FieldType::Decimal) {
                    throw new \InvalidArgumentException(sprintf("Field '%s' is not numeric.", $measure->field));
                }
            }

            $specs[] = [
                'alias' => $measure->alias,
                'function' => $measure->function->value,
                'column' => $column,
                'fromColumn' => $fromColumn,
                'filters' => $this->aggregateFilters($meta, $measure->filters, $readable),
                'denominatorFilters' => $this->aggregateFilters($meta, $measure->denominatorFilters, $readable),
            ];
        }

        return $specs;
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<array{alias: string, function: string, column: ?string, filters: array<string, mixed>, denominatorFilters: array<string, mixed>}> $measures
     * @param list<string> $aliases
     * @return array<string, float|null>
     */
    private function aggregateValues(array $raw, array $measures, array $aliases): array
    {
        $values = [];
        foreach ($measures as $i => $measure) {
            $value = $raw['m' . $i] ?? null;
            // A count over nothing is zero; an average or ratio over nothing is undefined.
            $values[$aliases[$i]] = $value === null
                ? ($measure['function'] === 'count' || $measure['function'] === 'sum' ? 0.0 : null)
                : (float) $value;
        }

        return $values;
    }

    /**
     * Traduce $meta->searchFields (EntityMeta - antes un default fijo acá
     * mismo, ahora declarado por cada EntityDefinition, ver su docblock y
     * el de LabelDefinition::searchFields()) a columnas fisicas,
     * descartando en silencio la que no exista o que este actor no pueda
     * leer - a diferencia de columnForReadableField() (usado arriba para
     * $filters/$orderBy, que SI tira si el llamador pidio explicitamente un
     * campo invalido), acá una entidad puede legítimamente no tener uno de
     * sus campos declarados como buscables leíble para este actor, y eso
     * no es un error de nadie - mismo espíritu que searchLabel() con una
     * relación inexistente. Devuelve [] sin tocar la base cuando no hay
     * término de búsqueda - fetchRows()/countRows() ya tratan una lista
     * vacía como "sin búsqueda".
     *
     * @param array<int, string> $readableForFilters
     * @return array<int, string>
     */
    private function buildSearchColumns(EntityMeta $meta, ?string $search, array $readableForFilters): array
    {
        if ($search === null || trim($search) === '') {
            return [];
        }

        $columns = [];
        foreach ($meta->searchFields as $logicalName) {
            $field = $meta->fieldByLogicalName($logicalName);
            if ($field === null || $field->visibility === FieldVisibility::Internal || $field->visibility === FieldVisibility::Deprecated) {
                continue;
            }

            if ($field->visibility === FieldVisibility::Standard && !in_array($logicalName, $readableForFilters, true)) {
                continue;
            }

            $columns[] = $field->column;
        }

        return $columns;
    }

    public function create(string $entityType, array $data, UserContext $actor): string
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Create);

        if ($entityType === 'User' && $this->trial?->isEnabled()) {
            throw new TrialLimitException('La prueba gratuita incluye un solo usuario.');
        }

        [$data, $requestedTeams] = $this->extractTeams($data);

        $rolesForCreate = $predicate->fullAccess
            ? $this->rolesGrantingFullAccess($predicate)
            : $predicate->contributingRoleIds;

        // A field the request left empty starts with its default expression;
        // a value that came in always wins.
        $editableByRole = $this->fieldSecurity->editableFields($rolesForCreate, $entityType);
        $appliedDefaults = [];
        foreach ($this->expressionDefaults($meta, $actor, $editableByRole) as $name => $value) {
            if (!array_key_exists($name, $data) || $data[$name] === null || $data[$name] === '') {
                $data[$name] = $value;
                $appliedDefaults[] = $name;
            }
        }

        // Un campo de solo lectura no lo escribe la persona, pero sí puede
        // arrancar con su valor por defecto.
        $editableForCreate = array_values(array_unique([...$this->withoutReadOnly($meta, $editableByRole, $actor), ...$appliedDefaults]));

        // Lo que una dependencia deja de solo lectura se ignora (salvo un
        // valor por defecto); se vuelve a evaluar sin esos valores.
        $isNew = [FieldDependency::RECORD_STATE => FieldDependency::STATE_NEW];
        $dependencyState = $this->dependencyEvaluator->evaluate($meta->fieldDependencies, $data + $isNew);
        if ($this->dropDependencyReadOnly($dependencyState, $data, $appliedDefaults, $actor)) {
            $dependencyState = $this->dependencyEvaluator->evaluate($meta->fieldDependencies, $data + $isNew);
        }

        // enforceMissingRequired: true - un alta debe dejar resuelto todo
        // campo "Requerido", venga o no en $data, a diferencia de
        // update() más abajo.
        $columns = $this->mapper->toColumns($meta, $data, $editableForCreate, enforceMissingRequired: true, hiddenFields: $dependencyState->hiddenNames());
        $this->assertConditionalRequired($meta, $dependencyState, $editableForCreate, $columns, null, null);
        $this->assertActionResponse($meta, $columns, null, $actor);
        $this->files?->assertReferences($meta, $columns, null, $actor);
        $this->assertReferencesExist($meta, $columns, null);
        $this->assertSelectableLinks($meta, $columns, null);

        $id = $this->ids->generate();
        $columns['id'] = $id;

        // Audit is never client-supplied: toColumns() already refuses a
        // System field in the payload, so this cannot be an override.
        // Guarded by what the entity actually declares - User/Team/Role
        // carry no audit columns, and writing them would be a SQL error.
        if ($meta->fieldByLogicalName('createdById') !== null) {
            $columns['created_by_id'] = $actor->userId;
        }
        if ($meta->fieldByLogicalName('modifiedById') !== null) {
            $columns['modified_by_id'] = $actor->userId;
        }

        // Inherited from the actor unless their role let them set it.
        if ($meta->supportsOwnScope && !array_key_exists('assigned_user_id', $columns)) {
            $columns['assigned_user_id'] = $actor->userId;
        }

        $this->assertMayAssign($columns['assigned_user_id'] ?? null, $actor);

        $teams = $this->resolveTeams($meta, $requestedTeams, $actor, $predicate, inheritWhenAbsent: true);
        $this->assertTeamsExist($meta, $requestedTeams);

        // El folio de un campo autonumérico: se toma antes de las fórmulas para
        // que una fórmula pueda usarlo (por ejemplo, para armar el nombre).
        $columns = $this->assignAutonumbers($meta, $columns);

        // Campos calculados: corre DESPUES de que id/audit/
        // assignedUserId ya estan en $columns, para que una formula de
        // creado pueda referenciarlos - y ANTES de transactional(), para
        // que una formula rota aborte la escritura entera sin tocar la
        // base (fail closed, misma logica que toColumns() siendo todo-o-
        // nada).
        $columns = $this->applyComputedFields($meta, $columns, $columns);

        try {
            $this->gateway->transactional(function () use ($meta, $columns, $teams, $entityType, $id, $actor): void {
                $this->gateway->insert($meta->table, $columns);
                $this->files?->attach($meta, $columns, $id, null);

                if ($teams !== null) {
                    $this->gateway->replaceTeams($entityType, $id, $teams);
                }

                $this->activity?->recordCreated($meta, $id, $actor);

                // Atomic rules run inside this transaction: if one fails, the
                // record that triggered it is not created either.
                if ($this->automation?->handles($entityType, ChangeKind::Created, AutomationMode::Atomic)) {
                    $this->automation->run(
                        new RecordChange($entityType, $id, ChangeKind::Created, null, $this->currentRecord($meta, $id), $this->ids->generate()),
                        AutomationMode::Atomic,
                    );
                }
            });
        } catch (InvalidFieldValueException $e) {
            throw $this->namedForStorageError($meta, $e);
        }

        $this->runEventualRules($meta, ChangeKind::Created, $id, null);

        return $id;
    }

    public function evaluatedDefaults(string $entityType, UserContext $actor): array
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Create);
        $roles = $predicate->fullAccess ? $this->rolesGrantingFullAccess($predicate) : $predicate->contributingRoleIds;

        return $this->expressionDefaults($meta, $actor, $this->fieldSecurity->editableFields($roles, $entityType));
    }

    /**
     * @param array<int, string> $editable Logical names this actor may write
     * @return array<string, string>
     */
    private function expressionDefaults(EntityMeta $meta, UserContext $actor, array $editable): array
    {
        if ($this->expressions === null) {
            return [];
        }

        $lookup = (new Automation\RecordLookup($this, $this->entities))->forActor($actor, silent: true);

        $values = [];
        foreach ($meta->fields as $field) {
            if ($field->defaultExpression === null || $field->defaultExpression === '' || !in_array($field->logicalName, $editable, true)) {
                continue;
            }

            try {
                $value = $this->expressions->evaluateExpression($field->defaultExpression, $meta, [], ['currentUserId' => $actor->userId, 'lookup' => $lookup]);
            } catch (\Throwable) {
                continue;
            }

            if ($value !== null && $value !== '' && !is_array($value)) {
                $values[$field->logicalName] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }

        return $values;
    }

    public function update(string $entityType, string $id, array $changes, UserContext $actor): void
    {
        $this->performUpdate($entityType, $id, $changes, $actor, false);
    }

    public function answerAction(string $entityType, string $id, array $changes, UserContext $actor): void
    {
        // Who may answer is decided per button (see assertMayAnswer), so
        // there is nothing to ask up front.
        $this->performUpdate($entityType, $id, $changes, $actor, true);
    }

    private function performUpdate(string $entityType, string $id, array $changes, UserContext $actor, bool $answering): void
    {
        if (SystemRecords::isProtected($entityType, $id)) {
            throw new ProtectedRecordException($entityType, $id);
        }

        // A service account turned into a person would be a second user.
        if ($entityType === 'User' && array_key_exists('userType', $changes) && $this->trial?->isEnabled()) {
            throw new TrialLimitException('La prueba gratuita incluye un solo usuario.');
        }

        $meta = $this->entities->get($entityType);
        $access = $answering ? Action::Read : Action::Edit;
        $predicate = $this->requireAccess($actor, $entityType, $access);

        $row = $this->gateway->fetchRow($meta->table, $id, $predicate->where);
        if ($row === null) {
            throw new AccessDeniedException($entityType, $access, $id);
        }

        $rolesWithAccess = $this->scopeResolver->rolesWithAccessToRow($actor, $entityType, $access, $row);
        if ($rolesWithAccess === []) {
            throw new AccessDeniedException($entityType, Action::Edit, $id);
        }

        $this->assertNotLocked($entityType, $id, $actor);

        [$changes, $requestedTeams] = $this->extractTeams($changes);

        // enforceMissingRequired se deja en false (default): no decir nada
        // de un campo "Requerido" en un update() debe dejarlo
        // exactamente como estaba, mismo principio que resolveTeams() usa
        // para equipos - solo un valor PRESENTE-pero-vacío en $changes
        // dispara la validación, adentro del propio toColumns().
        $editableForUpdate = $answering
            ? $this->answerFieldNames($meta, $this->fieldSecurity->readableFields($rolesWithAccess, $entityType))
            : $this->withoutAutonumber($meta, $this->withoutReadOnly($meta, $this->fieldSecurity->editableFields($rolesWithAccess, $entityType), $actor));

        // Dependencias: se comparan el estado antes y después de este
        // cambio. Solo se vacía u obliga lo que el propio cambio provoca (o
        // lo que el cliente tocó explícitamente), así un registro antiguo
        // que hoy no cumple una regla sigue pudiéndose editar en otras cosas.
        $dependencyBefore = $this->dependencyEvaluator->evaluate($meta->fieldDependencies, $this->logicalRecordFrom($meta, $row));
        $dependencyAfter = $this->dependencyEvaluator->evaluate($meta->fieldDependencies, [...$this->logicalRecordFrom($meta, $row), ...$changes]);

        // Lo que una dependencia deja de solo lectura no se modifica: se
        // ignora lo recibido y se vuelve a evaluar sin eso.
        if ($this->dropDependencyReadOnly($dependencyAfter, $changes, [], $actor)) {
            $dependencyAfter = $this->dependencyEvaluator->evaluate($meta->fieldDependencies, [...$this->logicalRecordFrom($meta, $row), ...$changes]);
        }

        $hiddenNow = [];
        foreach ($dependencyAfter->hiddenNames() as $name) {
            if ($name === $this->linkFieldBeingWritten) {
                continue;
            }
            if (array_key_exists($name, $changes)) {
                $hiddenNow[] = $name;
            } elseif (!$dependencyBefore->isHidden($name) && in_array($name, $editableForUpdate, true)) {
                $changes[$name] = null;
                $hiddenNow[] = $name;
            }
        }

        $columns = $this->mapper->toColumns($meta, $changes, $editableForUpdate, hiddenFields: $hiddenNow);
        $this->assertConditionalRequired($meta, $dependencyAfter, $editableForUpdate, $columns, $row, [$dependencyBefore, $changes]);
        $this->assertActionResponse($meta, $columns, $row, $actor);
        $this->assertMayAnswer($meta, $columns, $row, $actor, $answering);
        $this->files?->assertReferences($meta, $columns, $row, $actor);
        $this->assertReferencesExist($meta, $columns, $row);
        $this->assertSelectableLinks($meta, $columns, $row);
        if ($meta->fieldByLogicalName('modifiedById') !== null) {
            $columns['modified_by_id'] = $actor->userId;
        }

        $this->assertMayAssign($columns['assigned_user_id'] ?? null, $actor);

        $teams = $this->resolveTeams($meta, $requestedTeams, $actor, $predicate, inheritWhenAbsent: false);
        $this->assertTeamsExist($meta, $requestedTeams);

        // Campos calculados: el record que ve la formula es la
        // fila existente con este update ya aplicado encima, no solo los
        // campos que cambiaron - para que una formula pueda depender de
        // un campo que esta llamada no toco. Solo $columns (los cambios,
        // mas lo que la formula agregue) llega a gateway->update().
        $columns = $this->applyComputedFields($meta, $columns, [...$row, ...$columns]);

        try {
            $this->gateway->transactional(function () use ($meta, $id, $columns, $teams, $entityType, $row, $actor): void {
                $this->gateway->update($meta->table, $id, $columns);
                $this->files?->attach($meta, $columns, $id, $row);

                if ($teams !== null) {
                    $this->gateway->replaceTeams($entityType, $id, $teams);
                }

                $this->activity?->recordUpdated($meta, $id, $row, $columns, $actor);

                if ($this->automation?->handles($entityType, ChangeKind::Updated, AutomationMode::Atomic)) {
                    $this->automation->run(
                        new RecordChange(
                            $entityType,
                            $id,
                            ChangeKind::Updated,
                            $this->logicalRecordFrom($meta, $row) + ['id' => $id],
                            $this->currentRecord($meta, $id),
                            $this->ids->generate(),
                        ),
                        AutomationMode::Atomic,
                    );
                }
            });
        } catch (InvalidFieldValueException $e) {
            throw $this->namedForStorageError($meta, $e);
        }

        $this->runEventualRules($meta, ChangeKind::Updated, $id, $this->logicalRecordFrom($meta, $row) + ['id' => $id]);
    }

    /**
     * The fields an action answer may write: the button fields themselves
     * and the answer field they point to, limited to what the actor can read.
     *
     * @param array<int, string> $readable
     * @return array<int, string>
     */
    private function answerFieldNames(EntityMeta $meta, array $readable): array
    {
        $names = [];
        foreach ($meta->fields as $field) {
            if ($field->matrixActions) {
                $names[] = $field->logicalName;
            }
        }

        return array_values(array_intersect(array_unique($names), $readable));
    }

    /**
     * Runs the eventual rules of a save that is already confirmed. A failure
     * of a rule is logged by the engine and never reaches the caller: the
     * record is saved, and that is what the caller asked for.
     *
     * Deleting is the exception to "the record is still readable": by now it is
     * soft-deleted, so an eventual rule of a deletion cannot follow the
     * record's relations.
     *
     * @param array<string, mixed>|null $before
     */
    private function runEventualRules(EntityMeta $meta, ChangeKind $kind, string $id, ?array $before): void
    {
        if (!$this->automation?->handles($meta->name, $kind, AutomationMode::Eventual)) {
            return;
        }

        $after = $kind === ChangeKind::Deleted ? null : $this->currentRecord($meta, $id);

        $this->automation->run(
            new RecordChange($meta->name, $id, $kind, $before, $after, $this->ids->generate()),
            AutomationMode::Eventual,
        );
    }

    /**
     * Adds $delta to a numeric field in one statement the database evaluates,
     * so two adjustments of the same row at once cannot overwrite each other.
     * The permission engine applies as for update(): Edit on the row, and the
     * field must be editable by the actor. The entity's own formula runs again
     * on the adjusted value so computed fields stay in step, and only then do
     * the automation rules of the entity run, as for any other update.
     */
    public function adjustNumeric(string $entityType, string $id, string $field, string $delta, UserContext $actor): void
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Edit);
        $this->assertNotLocked($entityType, $id, $actor);

        $definition = $meta->fieldByLogicalName($field);
        if ($definition === null) {
            throw new FieldNotAllowedException($entityType, $field);
        }

        $before = null;
        $this->gateway->transactional(function () use ($meta, $predicate, $actor, $entityType, $id, $field, $delta, $definition, &$before): void {
            $row = $this->gateway->fetchRowForUpdate($meta->table, $id, $predicate->where);
            if ($row === null) {
                throw new AccessDeniedException($entityType, Action::Edit, $id);
            }

            $roles = $this->scopeResolver->rolesWithAccessToRow($actor, $entityType, Action::Edit, $row);
            if ($roles === []) {
                throw new AccessDeniedException($entityType, Action::Edit, $id);
            }

            if (!in_array($field, $this->fieldSecurity->editableFields($roles, $entityType), true)) {
                throw new FieldNotAllowedException($entityType, $field);
            }

            if ($definition->type !== FieldType::Int && $definition->type !== FieldType::Decimal) {
                throw new \InvalidArgumentException(sprintf("Field '%s' of '%s' is not numeric.", $field, $entityType));
            }

            $audit = $meta->fieldByLogicalName('modifiedById') !== null ? ['modified_by_id' => $actor->userId] : [];
            $this->gateway->adjustNumeric($meta->table, $id, $definition->column, $delta, $audit);

            if ($meta->formula !== null) {
                $fresh = $this->gateway->fetchRowForUpdate($meta->table, $id, null) ?? $row;
                $computed = $this->applyComputedFields($meta, [], $fresh);
                if ($computed !== []) {
                    $this->gateway->update($meta->table, $id, $computed);
                }
            }

            $before = $this->logicalRecordFrom($meta, $row) + ['id' => $id];

            if ($this->automation?->handles($entityType, ChangeKind::Updated, AutomationMode::Atomic)) {
                $this->automation->run(
                    new RecordChange($entityType, $id, ChangeKind::Updated, $before, $this->currentRecord($meta, $id), $this->ids->generate()),
                    AutomationMode::Atomic,
                );
            }
        });

        $this->runEventualRules($meta, ChangeKind::Updated, $id, $before);
    }

    /**
     * The record as it is right now, unmasked, in logical names: what the
     * automation engine receives. Read inside the save's own transaction, so
     * it sees what that save just wrote.
     *
     * @return array<string, mixed>
     */
    private function currentRecord(EntityMeta $meta, string $id): array
    {
        $row = $this->gateway->fetchRow($meta->table, $id, null)
            ?? throw new \LogicException(sprintf('Cannot read %s#%s back after saving it.', $meta->name, $id));

        return $this->logicalRecordFrom($meta, $row) + ['id' => $id];
    }

    /**
     * Deliberately duplicates update()'s own row+role resolution above
     * rather than extracting a shared private method between the two -
     * update() throws on "no access" and needs the fetched $row for the
     * write itself, this only ever needs to know whether to return []; two
     * short, independently-readable computations beat one with an extra
     * throw-or-return branch threaded through it.
     */
    /** Storage reports a column name; the person needs the field. */
    private function namedForStorageError(EntityMeta $meta, InvalidFieldValueException $e): InvalidFieldValueException
    {
        if ($e->entityType !== '') {
            return $e;
        }

        foreach ($meta->fields as $field) {
            if ($field->column === $e->field) {
                return $e->onField($field->logicalName, $meta->name);
            }
        }

        return $e->onField($e->field, $meta->name);
    }

    public function editableFieldNames(string $entityType, string $id, UserContext $actor): array
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->scopeResolver->resolve($actor, $entityType, Action::Edit);
        if ($predicate->noAccess) {
            return [];
        }

        $row = $this->gateway->fetchRow($meta->table, $id, $predicate->where);
        if ($row === null) {
            return [];
        }

        $rolesWithAccess = $this->scopeResolver->rolesWithAccessToRow($actor, $entityType, Action::Edit, $row);
        if ($rolesWithAccess === []) {
            return [];
        }

        return $this->withoutAutonumber($meta, $this->withoutReadOnly($meta, $this->fieldSecurity->editableFields($rolesWithAccess, $entityType), $actor));
    }

    /**
     * The same set list() accepts as sort or filter keys: a screen offers
     * only these, so it never asks for something the query would reject.
     */
    public function readableFieldNames(string $entityType, UserContext $actor): array
    {
        $predicate = $this->scopeResolver->resolve($actor, $entityType, Action::Read);
        if ($predicate->noAccess) {
            return [];
        }

        return $this->fieldSecurity->readableFields(
            $predicate->fullAccess ? $this->rolesGrantingFullAccess($predicate) : $predicate->contributingRoleIds,
            $entityType,
        );
    }

    public function creatableFieldNames(string $entityType, UserContext $actor): array
    {
        $predicate = $this->scopeResolver->resolve($actor, $entityType, Action::Create);
        if ($predicate->noAccess || ($entityType === 'User' && $this->trial?->isEnabled())) {
            return [];
        }

        $rolesForCreate = $predicate->fullAccess
            ? $this->rolesGrantingFullAccess($predicate)
            : $predicate->contributingRoleIds;

        return $this->withoutReadOnly($this->entities->get($entityType), $this->fieldSecurity->editableFields($rolesForCreate, $entityType), $actor);
    }

    /**
     * Fills the autonumber fields the new record did not bring. A value that
     * came with it (an import, the API) is kept as given, as long as nobody
     * else has it; a number the counter hands out that is already taken (for
     * example one loaded by an import) is skipped, never repeated.
     *
     * @param array<string, mixed> $columns
     * @return array<string, mixed>
     */
    private function assignAutonumbers(EntityMeta $meta, array $columns): array
    {
        foreach ($meta->fields as $field) {
            if ($field->format !== FieldFormat::Autonumber) {
                continue;
            }

            $given = $columns[$field->column] ?? null;
            if (is_string($given) && $given !== '') {
                if ($this->autonumberTaken($meta, $field, $given)) {
                    throw new DuplicateAutonumberException($field->logicalName, $given);
                }

                continue;
            }

            if ($this->sequences === null) {
                throw new \LogicException(sprintf('La numeración automática no está disponible: el campo "%s" de "%s" no se puede completar.', $field->logicalName, $meta->name));
            }

            for ($attempt = 0; $attempt < self::MAX_AUTONUMBER_ATTEMPTS; ++$attempt) {
                $value = $this->sequences->next($meta->name, $field->logicalName);
                if (!$this->autonumberTaken($meta, $field, $value)) {
                    $columns[$field->column] = $value;

                    continue 2;
                }
            }

            throw new \LogicException(sprintf('No se encontró un folio libre para "%s" de "%s": revisa el siguiente número configurado.', $field->logicalName, $meta->name));
        }

        return $columns;
    }

    private function autonumberTaken(EntityMeta $meta, FieldDefinition $field, string $value): bool
    {
        return $this->gateway->fetchRows($meta->table, null, [$field->column => $value], [], 1, 0) !== [];
    }

    /**
     * An autonumber is assigned once, when the record is created: nobody
     * edits it afterwards, not even a rule.
     *
     * @param array<int, string> $editable
     * @return array<int, string>
     */
    private function withoutAutonumber(EntityMeta $meta, array $editable): array
    {
        return array_values(array_filter(
            $editable,
            static fn (string $name): bool => $meta->fieldByLogicalName($name)?->format !== FieldFormat::Autonumber,
        ));
    }

    /**
     * Quita de lo editable los campos marcados "solo lectura": las personas y
     * las integraciones externas no los escriben. El actor Sistema (fórmulas
     * y reglas automáticas) sí.
     *
     * @param array<int, string> $editable
     * @return array<int, string>
     */
    private function withoutReadOnly(EntityMeta $meta, array $editable, UserContext $actor): array
    {
        if ($actor->userId === SystemRecords::USER_ID) {
            return $editable;
        }

        return array_values(array_filter(
            $editable,
            static fn (string $name): bool => $meta->fieldByLogicalName($name)?->readOnly !== true,
        ));
    }

    /**
     * Elimina de $values los campos que una dependencia deja de solo lectura
     * para este registro (menos los que acaban de recibir su valor por
     * defecto). Devuelve si quitó alguno. El actor Sistema no se ve afectado.
     *
     * @param array<string, mixed> $values
     * @param array<int, string> $keep
     */
    private function dropDependencyReadOnly(DependencyState $state, array &$values, array $keep, UserContext $actor): bool
    {
        if ($state->readOnly === [] || $actor->userId === SystemRecords::USER_ID) {
            return false;
        }

        $dropped = false;
        foreach (array_keys($state->readOnly) as $name) {
            if (array_key_exists($name, $values) && !in_array($name, $keep, true)) {
                unset($values[$name]);
                $dropped = true;
            }
        }

        return $dropped;
    }

    /**
     * B003: entity-type-level only, on purpose - see the interface
     * docblock for why this does not try to be row-scoped too.
     */
    public function canEditAny(string $entityType, UserContext $actor): bool
    {
        return !$this->scopeResolver->resolve($actor, $entityType, Action::Edit)->noAccess;
    }

    public function canReadAny(string $entityType, UserContext $actor): bool
    {
        return !$this->scopeResolver->resolve($actor, $entityType, Action::Read)->noAccess;
    }

    public function neighbours(string $entityType, string $id, UserContext $actor): array
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Read);

        return [
            'previous' => $this->gateway->fetchNeighbourId($meta->table, $id, $predicate->where, true),
            'next' => $this->gateway->fetchNeighbourId($meta->table, $id, $predicate->where, false),
        ];
    }

    public function canDeleteAny(string $entityType, UserContext $actor): bool
    {
        return !$this->scopeResolver->resolve($actor, $entityType, Action::Delete)->noAccess;
    }

    public function delete(string $entityType, string $id, UserContext $actor): void
    {
        if (SystemRecords::isProtected($entityType, $id)) {
            throw new ProtectedRecordException($entityType, $id);
        }

        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Delete);

        $row = $this->gateway->fetchRow($meta->table, $id, $predicate->where);
        if ($row === null) {
            throw new AccessDeniedException($entityType, Action::Delete, $id);
        }

        if ($this->scopeResolver->rolesWithAccessToRow($actor, $entityType, Action::Delete, $row) === []) {
            throw new AccessDeniedException($entityType, Action::Delete, $id);
        }

        $this->assertNotLocked($entityType, $id, $actor);

        if ($this->automation?->handles($entityType, ChangeKind::Deleted, AutomationMode::Atomic)) {
            // The rules run BEFORE the soft delete, while the record's
            // relations can still be read; one failing undoes the delete.
            $this->gateway->transactional(function () use ($meta, $entityType, $id, $row, $actor): void {
                $this->automation->run(
                    new RecordChange($entityType, $id, ChangeKind::Deleted, $this->logicalRecordFrom($meta, $row) + ['id' => $id], null, $this->ids->generate()),
                    AutomationMode::Atomic,
                );
                $this->gateway->softDelete($meta->table, $id);
                $this->activity?->recordDeleted($meta, $id, $actor);
            });
        } else {
            $this->gateway->transactional(function () use ($meta, $id, $actor): void {
                $this->gateway->softDelete($meta->table, $id);
                $this->activity?->recordDeleted($meta, $id, $actor);
            });
        }

        $this->runEventualRules($meta, ChangeKind::Deleted, $id, $this->logicalRecordFrom($meta, $row) + ['id' => $id]);
    }

    /**
     * B003: deliberately duplicates delete()'s own row+role resolution
     * above rather than extracting a shared private method between the
     * two - same reasoning editableFieldNames()'s docblock already gives
     * next to update(): delete() throws on "no access" and needs the
     * fetched $row for the write itself, this only ever needs to know
     * whether to return a bool.
     */
    public function isDeletable(string $entityType, string $id, UserContext $actor): bool
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->scopeResolver->resolve($actor, $entityType, Action::Delete);
        if ($predicate->noAccess) {
            return false;
        }

        $row = $this->gateway->fetchRow($meta->table, $id, $predicate->where);
        if ($row === null) {
            return false;
        }

        return $this->scopeResolver->rolesWithAccessToRow($actor, $entityType, Action::Delete, $row) !== [];
    }

    public function relate(
        string $sourceEntityType,
        string $sourceId,
        string $relationName,
        QueryCriteria $criteria,
        UserContext $actor,
    ): ResultCollection {
        $sourceMeta = $this->entities->get($sourceEntityType);

        $relation = null;
        foreach ($sourceMeta->relations as $candidate) {
            if ($candidate->name === $relationName) {
                $relation = $candidate;
                break;
            }
        }

        if ($relation === null) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown relation "%s" on entity "%s".',
                $relationName,
                $sourceEntityType,
            ));
        }

        // Reading a record's related records requires being able to read
        // the record itself - otherwise its relations become a way to
        // confirm it exists and enumerate what hangs off it.
        if ($this->find($sourceEntityType, $sourceId, $actor) === null) {
            throw new AccessDeniedException($sourceEntityType, Action::Read, $sourceId);
        }

        // The target entity's ACL is resolved from scratch. It is never
        // inherited from the source, whatever the source's scope was.
        $targetMeta = $this->entities->get($relation->targetEntity);
        $targetPredicate = $this->requireAccess($actor, $relation->targetEntity, Action::Read);

        $orderBy = [];
        $readable = $this->fieldSecurity->readableFields(
            $targetPredicate->fullAccess ? $this->rolesGrantingFullAccess($targetPredicate) : $targetPredicate->contributingRoleIds,
            $relation->targetEntity,
        );
        foreach ($criteria->orderBy as $logicalName => $direction) {
            $orderBy[$this->mapper->columnForReadableField($targetMeta, (string) $logicalName, $readable)] = $direction;
        }

        // HasMany splits in two, unlike the match() below might suggest:
        // ManyToMany and a junction-backed HasMany (viaTable set, e.g. a
        // future dedicated junction) share relateViaJunction(); a HasMany
        // with no junction table - what createRelation() always
        // produces - has no junction to join through at all, and is
        // resolved by relateViaForeignKey() instead (a plain filter on the
        // FK column that the reciprocal BelongsTo relation put on
        // $targetMeta). Previously, this second case was an
        // unconditional throw - nothing ever called relate() on this kind
        // of relation, because there was no picker/panel yet. B005: HasOne
        // (createOneToOneRelation()) is resolved by the exact same filter -
        // it never has a junction table either, the only difference is a
        // UNIQUE constraint on that FK column that this query never has to
        // know about, since it simply never sees more than one matching row.
        if (($relation->type === RelationType::HasMany || $relation->type === RelationType::HasOne) && $relation->viaTable === null) {
            [$rows, $total] = $this->relateViaForeignKey(
                $relation, $targetMeta, $sourceId, $targetPredicate, $orderBy, $criteria,
            );
        } else {
            [$rows, $total] = match ($relation->type) {
                RelationType::ManyToMany, RelationType::HasMany => $this->relateViaJunction(
                    $sourceEntityType, $sourceId, $relation->viaTable, $targetMeta, $targetPredicate, $orderBy, $criteria,
                ),
                RelationType::PolymorphicChildren => $this->relateViaParentColumns(
                    $sourceEntityType, $sourceId, $targetMeta, $targetPredicate, $orderBy, $criteria,
                ),
                default => throw new \InvalidArgumentException(sprintf(
                    'Relation "%s" on "%s" is of type "%s", which relate() does not handle yet.',
                    $relationName,
                    $sourceEntityType,
                    $relation->type->value,
                )),
            };
        }

        return new ResultCollection(
            $this->maskRows($targetMeta, $rows, $actor, Action::Read),
            $total,
        );
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: int} */
    private function relateViaJunction(
        string $sourceEntityType,
        string $sourceId,
        ?string $junctionTable,
        EntityMeta $targetMeta,
        ScopePredicate $targetPredicate,
        array $orderBy,
        QueryCriteria $criteria,
    ): array {
        if ($junctionTable === null) {
            throw new \InvalidArgumentException('A many-to-many relation needs a junction table.');
        }

        // entity_team is the generic one: it is shared by every entity, so
        // it needs the entity_type discriminator that a dedicated junction
        // table (account_contact) does not.
        // Comparacion contra el nombre FISICO: EntityMeta ya trae la tabla
        // puente prefijada, asi que compararla con el literal logico
        // daria falso en cualquier instalacion con prefijo.
        $isGeneric = $junctionTable === $this->naming->physical('entity_team');
        $sourceColumn = $isGeneric ? 'entity_id' : $this->junctionColumnFor($sourceEntityType);
        $targetColumn = $isGeneric ? 'team_id' : $this->junctionColumnFor($targetMeta->name);
        $extra = $isGeneric ? ['entity_type' => $sourceEntityType] : [];

        return [
            $this->gateway->fetchRowsViaJunction(
                $targetMeta->table, $junctionTable, $targetColumn, $sourceColumn, $sourceId,
                $targetPredicate->where, $orderBy, $criteria->limit, $criteria->offset, $extra,
            ),
            $this->gateway->countRowsViaJunction(
                $targetMeta->table, $junctionTable, $targetColumn, $sourceColumn, $sourceId,
                $targetPredicate->where, $extra,
            ),
        ];
    }

    /**
     * Resolves a HasMany (no junction table) by filtering
     * $targetMeta's own table on the FK column that its reciprocal
     * BelongsTo relation put there - the mirror image of BelongsTo's own
     * resolution, which is a plain column read (related()).
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function relateViaForeignKey(
        RelationDefinition $relation,
        EntityMeta $targetMeta,
        string $sourceId,
        ScopePredicate $targetPredicate,
        array $orderBy,
        QueryCriteria $criteria,
    ): array {
        $filters = [$this->fkColumnFor($targetMeta, $relation) => $sourceId];

        return [
            $this->gateway->fetchRows(
                $targetMeta->table, $targetPredicate->where, $filters, $orderBy, $criteria->limit, $criteria->offset,
            ),
            $this->gateway->countRows($targetMeta->table, $targetPredicate->where, $filters),
        ];
    }

    /**
     * Finds, on $targetMeta, the physical FK column that a HasMany/HasOne
     * relation's RECIPROCAL BelongsTo put there - resolved directly by
     * $relation->counterpartName (the reciprocal relation's own name from
     * the same xplaya_relation_definition row), never by searching
     * $targetMeta for "the" BelongsTo that matches type+targetEntity. That
     * search used to be safe pre-B005, when the schema refused a second
     * relation between the same pair of entities in either direction - a
     * self-relation with two names (e.g. "padre"/"revisor" on the same
     * entity) or any second relation between the same pair makes it
     * genuinely ambiguous, so this never guesses between candidates. See
     * fkColumnForType() for the one caller that still has to search by
     * type (it never has a specific relation name to work from) and
     * rejects ambiguity explicitly instead.
     */
    private function fkColumnFor(EntityMeta $targetMeta, RelationDefinition $relation): string
    {
        if ($relation->counterpartName === null) {
            throw new \LogicException(sprintf(
                'La relacion "%s" en "%s" no tiene un nombre de contraparte registrado - relate() no puede resolver su columna FK.',
                $relation->name,
                $targetMeta->name,
            ));
        }

        return $targetMeta->columnFor($relation->counterpartName . 'Id');
    }

    /**
     * Mismo objetivo que fkColumnFor(), pero para excludingAlreadyRelated()/
     * onlyUnassignedTo(): el picker (EntityPickerSearchController) solo les
     * pasa un TIPO de entidad (excludeRelatedToType), nunca el nombre de
     * una relacion puntual - hacerlo pasar el nombre exacto significaria
     * tocar tambien la URL/JS del picker, fuera de alcance de B005. Sigue
     * resolviendo por tipo+direccion como antes, pero ahora rechaza
     * explicitamente la ambiguedad (mas de un candidato) en vez de adivinar
     * el primero que encuentre en silencio: self-relations y relaciones
     * multiples entre el mismo par (B005) hacen que esa ambiguedad sea
     * real. Los dos llamadores ya degradan a busqueda sin filtrar ante
     * \LogicException (mismo catch de siempre en searchLabel()).
     */
    private function fkColumnForType(EntityMeta $targetMeta, string $sourceEntityType): string
    {
        $matches = array_values(array_filter(
            $targetMeta->relations,
            static fn (RelationDefinition $candidate): bool => $candidate->type === RelationType::BelongsTo
                && $candidate->targetEntity === $sourceEntityType,
        ));

        if (count($matches) !== 1) {
            throw new \LogicException(sprintf(
                '"%s" tiene %d relacion(es) BelongsTo hacia "%s" - se necesita exactamente una para no adivinar.',
                $targetMeta->name,
                count($matches),
                $sourceEntityType,
            ));
        }

        return $targetMeta->columnFor($matches[0]->name . 'Id');
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: int} */
    private function relateViaParentColumns(
        string $sourceEntityType,
        string $sourceId,
        EntityMeta $targetMeta,
        ScopePredicate $targetPredicate,
        array $orderBy,
        QueryCriteria $criteria,
    ): array {
        // EspoCRM's linkParent, seen from the parent's side: filter the
        // child table by its parent_type/parent_id columns, ANDed on top of
        // the child entity's own read predicate - never replacing it.
        $filters = ['parent_type' => $sourceEntityType, 'parent_id' => $sourceId];

        return [
            $this->gateway->fetchRows(
                $targetMeta->table, $targetPredicate->where, $filters, $orderBy, $criteria->limit, $criteria->offset,
            ),
            $this->gateway->countRows($targetMeta->table, $targetPredicate->where, $filters),
        ];
    }

    public function searchLabel(
        string $entityType,
        string $term,
        UserContext $actor,
        int $limit = 20,
        ?string $excludeRelatedToType = null,
        ?string $excludeRelatedToId = null,
        bool $onlyUnassignedTo = false,
        ?string $forEntityType = null,
        ?string $forRelation = null,
    ): ResultCollection {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Read);

        $scope = $predicate->where;

        // Regla de selección de la relación desde la que se elige: deja
        // fuera del buscador lo que no cumple. No es control de acceso, solo
        // lo que se ofrece para vincular.
        if ($forEntityType !== null && $forRelation !== null && $this->selectionRules !== null) {
            $rule = $this->selectionRules->forRelation($forEntityType, $forRelation);
            $fragment = $rule !== null && $rule->entityName === $entityType ? $this->selectionCompiler->compile($meta, $rule) : null;
            if ($fragment !== null) {
                $scope = $this->combineScope($scope, $fragment->sql, $fragment->parameters);
            }
        }
        if ($excludeRelatedToType !== null) {
            try {
                // Cuando el picker pide "solo disponibles", la
                // columna FK debe estar vacía del todo - más estricto que
                // "no apunta a ESTE registro", porque también
                // descarta lo que ya pertenece a OTRO registro de la misma
                // relación (evita robarle un hijo a otro padre sin querer).
                // Si no se pide, se mantiene el filtro original.
                $scope = $onlyUnassignedTo
                    ? $this->onlyUnassignedTo($meta, $excludeRelatedToType, $scope)
                    : ($excludeRelatedToId !== null
                        ? $this->excludingAlreadyRelated($meta, $excludeRelatedToType, $excludeRelatedToId, $scope)
                        : $scope);
            } catch (\LogicException) {
                // $entityType has no BelongsTo relation pointing back at
                // $excludeRelatedToType - a stale or malformed request (the
                // relation catalog changed since the page rendered, or a
                // hand-crafted query string). Degrade to an unfiltered
                // search rather than a 500, same spirit as the
                // AccessException handling in EntityPickerSearchController.
            }
        }

        $readable = $this->fieldSecurity->readableFields(
            $predicate->fullAccess ? $this->rolesGrantingFullAccess($predicate) : $predicate->contributingRoleIds,
            $entityType,
        );

        $labelField = $meta->layout->listFields[0] ?? null;
        $term = trim($term);

        $hasUsableLabel = $labelField !== null
            && $meta->fieldByLogicalName($labelField) !== null
            && in_array($labelField, $readable, true);

        // Se busca en los campos de búsqueda de la entidad (el mismo criterio
        // que el cuadro de búsqueda del listado: nombre, descripción...) y
        // además en la primera columna del listado. Buscar solo en esa
        // columna dejaba sin resultados un nombre que existe cuando el
        // listado empieza por otro campo.
        $searchColumns = $term === '' ? [] : $this->buildSearchColumns($meta, $term, $readable);
        if ($hasUsableLabel) {
            $labelColumn = $this->mapper->columnForReadableField($meta, $labelField, $readable);
            if (!in_array($labelColumn, $searchColumns, true)) {
                $searchColumns[] = $labelColumn;
            }
        }

        if ($searchColumns === [] || $term === '') {
            // Sin campo etiqueta legible por este actor, o sin término
            // todavía (el picker recién abrió el modal) - se degrada a
            // listar sin filtrar en vez de fallar: un picker vacío es peor
            // que uno sin buscador.
            $rows = $this->gateway->fetchRows($meta->table, $scope, [], [], $limit, 0);

            return new ResultCollection($this->maskRows($meta, $rows, $actor, Action::Read), count($rows));
        }

        $rows = $this->gateway->fetchRows($meta->table, $scope, [], [], $limit, 0, $searchColumns, $term);

        return new ResultCollection($this->maskRows($meta, $rows, $actor, Action::Read), count($rows));
    }

    /**
     * ANDs an extra "no está ya apuntando a este registro" sobre el scope de
     * lectura - lo que usa el picker de "Seleccionar registros relacionados"
     * para no volver a ofrecer lo que la tabla de arriba ya
     * lista (reporte real de Cristian - sin esto, el picker
     * mostraba exactamente las mismas filas ya relacionadas, porque un
     * searchLabel() genérico no tenía forma de saber que se lo llamaba en
     * el contexto de una relación puntual).
     *
     * Mismo lookup que fkColumnFor() (usado por relate()) - columna física,
     * no nombre lógico, porque esto alimenta directo un QueryFragment a
     * nivel de gateway, no un payload que pase por RowMapper.
     */
    private function excludingAlreadyRelated(EntityMeta $meta, string $relatedType, string $relatedId, ?QueryFragment $existing): QueryFragment
    {
        $column = $meta->table . '.' . $this->fkColumnForType($meta, $relatedType);

        return $this->combineScope(
            $existing,
            sprintf('(%s IS NULL OR %s != :pickerExcludeId)', $column, $column),
            ['pickerExcludeId' => $relatedId],
        );
    }

    /**
     * ANDs "esta columna FK está vacía" sobre el scope de lectura - el
     * botón "Solo disponibles", activado por defecto, del picker
     * multi: a diferencia de excludingAlreadyRelated() (que sólo saca lo
     * que ya apunta a ESTE registro), esto saca cualquier fila ya asignada
     * a CUALQUIER registro de la relación, para no reasignar sin querer
     * algo que ya pertenece a otra entidad. Mismo fkColumnFor() que el
     * resto de este archivo.
     */
    private function onlyUnassignedTo(EntityMeta $meta, string $relatedType, ?QueryFragment $existing): QueryFragment
    {
        $column = $meta->table . '.' . $this->fkColumnForType($meta, $relatedType);

        return $this->combineScope($existing, sprintf('%s IS NULL', $column));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function combineScope(?QueryFragment $existing, string $sql, array $parameters = []): QueryFragment
    {
        if ($existing === null) {
            return new QueryFragment($sql, $parameters);
        }

        return new QueryFragment(
            sprintf('(%s) AND (%s)', $existing->sql, $sql),
            $existing->parameters + $parameters,
        );
    }

    /**
     * Delegates to Access\Meta\JunctionNaming - shared with
     * Admin\SchemaSynchronizer::createManyToManyRelation() (B004's write/
     * declaration side) precisely so the two can never derive different
     * column names for the same entity. See that class's docblock.
     */
    private function junctionColumnFor(string $entityName): string
    {
        return JunctionNaming::columnFor($entityName);
    }

    /**
     * B004: links $sourceId to $targetId through a ManyToMany relation's
     * dedicated junction table - the "Seleccionar registros relacionados"
     * button's write path for a relation type relate() could already READ
     * (relateViaJunction()) but nothing could ever WRITE to. Approved
     * permission model (Q2): Action::Edit on the SOURCE record - the same
     * boundary editing any of its own fields already requires - and only
     * Action::Read on the TARGET, since no field of the target is actually
     * modified (unlike EntityRelationAttachController's FK-update path for
     * a plain HasMany, which needs Edit on the target because it is
     * literally writing the target's own FK column).
     *
     * Only reaches a relation with RelationDefinition::$isManaged true - see
     * that property's docblock for why a hardcoded ManyToMany (Task.teams,
     * User.roles, etc.) can never reach this generic write path.
     *
     * Idempotent by design (EntityGatewayInterface::linkViaJunction()'s own
     * tombstone-safe upsert): attaching an already-attached pair is a no-op,
     * never a duplicate-key error.
     */
    public function attachManyToMany(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        $relation = $this->resolveManyToManyRelation($sourceEntityType, $relationName);

        $sourceRow = $this->requireEditAccessToRow($sourceEntityType, $sourceId, $actor);
        $this->assertRelationUnlockedForRow($this->entities->get($sourceEntityType), $sourceRow, $relationName, $actor);

        if ($this->find($relation->targetEntity, $targetId, $actor) === null) {
            throw new AccessDeniedException($relation->targetEntity, Action::Read, $targetId);
        }
        $this->assertSelectable($this->entities->get($sourceEntityType), $relationName, $targetId);

        $this->gateway->linkViaJunction(
            $relation->viaTable,
            $this->junctionColumnFor($sourceEntityType),
            $sourceId,
            $this->junctionColumnFor($relation->targetEntity),
            $targetId,
        );
    }

    /** The "Quitar" button's write path for a ManyToMany relation - see attachManyToMany() for the shared permission model and scope. */
    public function detachManyToMany(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        $relation = $this->resolveManyToManyRelation($sourceEntityType, $relationName);

        $sourceRow = $this->requireEditAccessToRow($sourceEntityType, $sourceId, $actor);
        $this->assertRelationUnlockedForRow($this->entities->get($sourceEntityType), $sourceRow, $relationName, $actor);

        if ($this->find($relation->targetEntity, $targetId, $actor) === null) {
            throw new AccessDeniedException($relation->targetEntity, Action::Read, $targetId);
        }

        $this->gateway->unlinkViaJunction(
            $relation->viaTable,
            $this->junctionColumnFor($sourceEntityType),
            $sourceId,
            $this->junctionColumnFor($relation->targetEntity),
            $targetId,
        );
    }

    /**
     * Vincula $targetId al padre editando la clave foránea del hijo
     * (HasMany sin tabla puente). Es el mismo update() de siempre sobre el
     * hijo - con su permiso de Edición - precedido de la comprobación de que
     * la relación no esté bloqueada por una dependencia del padre.
     */
    public function attachByForeignKey(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        $this->writeForeignKeyLink($sourceEntityType, $sourceId, $relationName, $targetId, $sourceId, $actor);
    }

    public function detachByForeignKey(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        $this->writeForeignKeyLink($sourceEntityType, $sourceId, $relationName, $targetId, null, $actor);
    }

    private function writeForeignKeyLink(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, ?string $value, UserContext $actor): void
    {
        $sourceMeta = $this->entities->get($sourceEntityType);
        $relation = $sourceMeta->relation($relationName);

        if ($relation === null || $relation->type !== RelationType::HasMany || $relation->viaTable !== null) {
            throw new \InvalidArgumentException(sprintf(
                '"%s" has no foreign-key relation "%s".',
                $sourceEntityType,
                $relationName,
            ));
        }

        $predicate = $this->requireAccess($actor, $sourceEntityType, Action::Read);
        $sourceRow = $this->gateway->fetchRow($sourceMeta->table, $sourceId, $predicate->where);
        if ($sourceRow === null) {
            throw new AccessDeniedException($sourceEntityType, Action::Read, $sourceId);
        }

        $this->assertRelationUnlockedForRow($sourceMeta, $sourceRow, $relationName, $actor);

        $fkField = $relation->counterpartName !== null
            ? $relation->counterpartName . 'Id'
            : $this->reciprocalFkFieldName($this->entities->get($relation->targetEntity), $sourceEntityType);

        if ($value !== null) {
            $this->assertSelectable($sourceMeta, $relationName, $targetId);
        }

        $this->linkFieldBeingWritten = $fkField;
        try {
            $this->update($relation->targetEntity, $targetId, [$fkField => $value], $actor);
        } finally {
            $this->linkFieldBeingWritten = null;
        }

        // A field dependency can still make the link field read-only on this
        // record, and a read-only value is dropped by the save without any
        // error. Confirm the link really changed instead of reporting a
        // success that wrote nothing.
        $targetMeta = $this->entities->get($relation->targetEntity);
        $stored = $this->gateway->fetchRow($targetMeta->table, $targetId, null);
        $current = $stored[$targetMeta->columnFor($fkField)] ?? null;
        if ($stored !== null && (string) ($current ?? '') !== (string) ($value ?? '')) {
            throw new RelationLinkNotAppliedException($relation->targetEntity, $targetId);
        }
    }

    /**
     * Rejects a save that points a field at a record that does not exist (or
     * was deleted): relations, lists fed by an entity, the assigned user and
     * the parent of a linked record. Only a value that is being set or
     * changed is checked, so an old broken link never blocks other edits.
     *
     * @param array<string, mixed> $columns
     * @param array<string, mixed>|null $previousRow
     */
    private function assertReferencesExist(EntityMeta $meta, array $columns, ?array $previousRow): void
    {
        $targets = [];
        foreach ($meta->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo) {
                $targets[$relation->name . 'Id'] = $relation->targetEntity;
            }
        }
        foreach ($meta->fields as $field) {
            if ($field->enumSourceEntity !== null) {
                $targets[$field->logicalName] = $field->enumSourceEntity;
            }
        }
        if ($meta->supportsOwnScope) {
            $targets['assignedUserId'] = 'User';
        }

        foreach ($targets as $name => $entity) {
            $this->assertReferenceExists($meta, $name, $entity, $columns, $previousRow);
        }

        $type = $meta->fieldByLogicalName('parentType');
        $parent = $meta->fieldByLogicalName('parentId');
        if ($type !== null && $parent !== null && (array_key_exists($type->column, $columns) || array_key_exists($parent->column, $columns))) {
            $record = [...($previousRow ?? []), ...$columns];
            $entity = (string) ($record[$type->column] ?? '');
            if ($entity !== '' && (string) ($record[$parent->column] ?? '') !== '') {
                if (!$this->entities->has($entity)) {
                    throw (new InvalidFieldValueException('parentType', 'no es una entidad que exista.'))->onField('parentType', $meta->name);
                }
                // A new type makes the same id point somewhere else.
                $typeChanged = $previousRow !== null && (string) ($previousRow[$type->column] ?? '') !== $entity;
                $this->assertReferenceExists($meta, 'parentId', $entity, $record, $typeChanged ? null : $previousRow);
            }
        }
    }

    /**
     * @param array<string, mixed> $columns
     * @param array<string, mixed>|null $previousRow
     */
    private function assertReferenceExists(EntityMeta $meta, string $fieldName, string $targetEntity, array $columns, ?array $previousRow): void
    {
        $field = $meta->fieldByLogicalName($fieldName);
        if ($field === null || !$this->entities->has($targetEntity)) {
            return;
        }
        $value = (string) ($columns[$field->column] ?? '');
        if ($value === '' || ($previousRow !== null && (string) ($previousRow[$field->column] ?? '') === $value)) {
            return;
        }
        if ($this->gateway->fetchRow($this->entities->get($targetEntity)->table, $value, null) === null) {
            throw (new InvalidFieldValueException($fieldName, 'apunta a un registro que no existe.'))->onField($fieldName, $meta->name);
        }
    }

    /** @param array<int, string>|null $requested */
    private function assertTeamsExist(EntityMeta $meta, ?array $requested): void
    {
        if ($requested === null || !$this->entities->has('Team')) {
            return;
        }
        $table = $this->entities->get('Team')->table;
        foreach ($requested as $teamId) {
            if ($this->gateway->fetchRow($table, $teamId, null) === null) {
                throw (new InvalidFieldValueException(self::TEAMS_KEY, 'incluye un equipo que no existe.'))->onField(self::TEAMS_KEY, $meta->name);
            }
        }
    }

    /**
     * Rejects a save that points a BelongsTo field at a record the selection
     * rule of that relation does not allow. Only a value that is being set
     * or changed is checked: a link made before the rule existed, or before
     * the record stopped meeting it, is never touched by an unrelated edit.
     *
     * @param array<string, mixed> $columns
     * @param array<string, mixed>|null $previousRow
     */
    private function assertSelectableLinks(EntityMeta $meta, array $columns, ?array $previousRow): void
    {
        if ($this->selectionRules === null) {
            return;
        }
        foreach ($meta->relations as $relation) {
            if ($relation->type !== RelationType::BelongsTo || $meta->fieldByLogicalName($relation->name . 'Id') === null) {
                continue;
            }
            $column = $meta->columnFor($relation->name . 'Id');
            $value = $columns[$column] ?? null;
            if ($value === null || $value === '' || ($previousRow !== null && (string) ($previousRow[$column] ?? '') === (string) $value)) {
                continue;
            }
            $this->assertSelectable($meta, $relation->name, (string) $value);
        }
    }

    private function assertSelectable(EntityMeta $owner, string $relationName, string $targetId): void
    {
        $rule = $this->selectionRules?->forRelation($owner->name, $relationName);
        if ($rule === null || !$rule->enforce) {
            return;
        }
        $targetMeta = $this->entities->get($rule->entityName);
        $fragment = $this->selectionCompiler->compile($targetMeta, $rule);
        if ($fragment !== null && $this->gateway->fetchRow($targetMeta->table, $targetId, $fragment) === null) {
            throw new SelectionRuleException($rule->entityName, $rule->name);
        }
    }

    private function reciprocalFkFieldName(EntityMeta $targetMeta, string $sourceEntityType): string
    {
        foreach ($targetMeta->relations as $candidate) {
            if ($candidate->type === RelationType::BelongsTo && $candidate->targetEntity === $sourceEntityType) {
                return $candidate->name . 'Id';
            }
        }

        throw new \LogicException(sprintf('"%s" has no BelongsTo relation pointing back at "%s".', $targetMeta->name, $sourceEntityType));
    }

    public function isLocked(string $entityType, string $id, UserContext $actor): bool
    {
        if ($this->locks === null) {
            return false;
        }

        $predicate = $this->scopeResolver->resolve($actor, $entityType, Action::Read);
        if ($predicate->noAccess) {
            return false;
        }

        $meta = $this->entities->get($entityType);
        if ($this->gateway->fetchRow($meta->table, $id, $predicate->where) === null) {
            return false;
        }

        return $this->locks->isLocked($entityType, $id);
    }

    public function lockedIds(string $entityType, array $ids): array
    {
        return $this->locks?->lockedAmong($entityType, $ids) ?? [];
    }

    public function setLocked(string $entityType, string $id, bool $locked, UserContext $actor): void
    {
        if ($this->locks === null) {
            throw new \LogicException('El bloqueo de registros no está disponible en esta instalación.');
        }

        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Edit);

        $row = $this->gateway->fetchRow($meta->table, $id, $predicate->where);
        if ($row === null || $this->scopeResolver->rolesWithAccessToRow($actor, $entityType, Action::Edit, $row) === []) {
            throw new AccessDeniedException($entityType, Action::Edit, $id);
        }

        $this->locks->setLocked($entityType, $id, $locked, $actor->userId);
    }

    /**
     * A locked record rejects edits and deletes from people. The system actor
     * is exempt, like it is for read-only fields: it is who the automations
     * run as, and a rule that keeps a locked record consistent (a total, a
     * stock level) must still be able to write.
     */
    private function assertNotLocked(string $entityType, string $id, UserContext $actor): void
    {
        if ($this->locks !== null && $actor->userId !== SystemRecords::USER_ID && $this->locks->isLocked($entityType, $id)) {
            throw new RecordLockedException($entityType, $id);
        }
    }

    public function lockedRelations(string $entityType, string $id, UserContext $actor): array
    {
        $meta = $this->entities->get($entityType);
        if ($meta->fieldDependencies === [] || $actor->userId === SystemRecords::USER_ID) {
            return [];
        }

        $predicate = $this->scopeResolver->resolve($actor, $entityType, Action::Read);
        if ($predicate->noAccess) {
            return [];
        }

        $row = $this->gateway->fetchRow($meta->table, $id, $predicate->where);

        return $row === null ? [] : $this->lockedRelationNamesFor($meta, $row, $actor);
    }

    public function assertRelationUnlocked(string $entityType, string $id, string $relationName, UserContext $actor): void
    {
        if (in_array($relationName, $this->lockedRelations($entityType, $id, $actor), true)) {
            throw new RelationLockedException($entityType, $relationName);
        }
    }

    /** @param array<string, mixed> $row Fila física completa del padre */
    private function assertRelationUnlockedForRow(EntityMeta $meta, array $row, string $relationName, UserContext $actor): void
    {
        if (in_array($relationName, $this->lockedRelationNamesFor($meta, $row, $actor), true)) {
            throw new RelationLockedException($meta->name, $relationName);
        }
    }

    /**
     * Relaciones declaradas por un administrador (las hardcodeadas ya tienen
     * su propia pantalla) a las que alguna dependencia de "solo lectura"
     * apunta y cuya condición se cumple en $row. Si el nombre es también el de
     * un campo, manda el campo.
     *
     * @param array<string, mixed> $row
     * @return array<int, string>
     */
    private function lockedRelationNamesFor(EntityMeta $meta, array $row, UserContext $actor): array
    {
        if ($meta->fieldDependencies === [] || $actor->userId === SystemRecords::USER_ID) {
            return [];
        }

        $state = $this->dependencyEvaluator->evaluate($meta->fieldDependencies, $this->logicalRecordFrom($meta, $row));

        $locked = [];
        foreach (array_keys($state->readOnly) as $name) {
            $relation = $meta->relation((string) $name);
            if ($relation === null || $meta->fieldByLogicalName((string) $name) !== null || !$relation->isManaged) {
                continue;
            }

            $lockable = match ($relation->type) {
                RelationType::HasMany => $relation->viaTable === null,
                RelationType::ManyToMany => $relation->viaTable !== null,
                RelationType::HasOne => true,
                default => false,
            };

            if ($lockable) {
                $locked[] = (string) $name;
            }
        }

        return $locked;
    }

    /**
     * Resolves $relationName on $sourceEntityType to a genuinely
     * admin-declared, dedicated-junction ManyToMany relation, or throws -
     * the one gate attachManyToMany()/detachManyToMany() share.
     * $relation->isManaged rules out every hardcoded ManyToMany
     * (Task.teams, User.roles/teams, Team.users, Role.users): those already
     * have their own dedicated write path and UI (Access\DataAccess::
     * replaceTeams(), HumanUserGatewayInterface::replaceUserTeams()) - this
     * method existing at all must never open a second, competing way to
     * write to entity_team/user_team/user_role.
     */
    private function resolveManyToManyRelation(string $sourceEntityType, string $relationName): RelationDefinition
    {
        $sourceMeta = $this->entities->get($sourceEntityType);
        $relation = $sourceMeta->relation($relationName);

        if ($relation === null || $relation->type !== RelationType::ManyToMany || $relation->viaTable === null || !$relation->isManaged) {
            throw new \InvalidArgumentException(sprintf(
                '"%s" has no attachable many-to-many relation "%s".',
                $sourceEntityType,
                $relationName,
            ));
        }

        return $relation;
    }

    /**
     * Same row+role resolution update() itself runs before writing, exposed
     * here as its own check with no write attached - attachManyToMany()/
     * detachManyToMany() need exactly this authorization (Edit on the
     * source record) without update()'s payload-to-columns machinery, which
     * a junction write has no use for. Deliberately duplicated rather than
     * extracted for update() to share, same reasoning as
     * editableFieldNames()'s own docblock: update() needs the fetched row
     * for the write itself, this only ever needs to know whether access
     * exists at all.
     */
    /** @return array<string, mixed> La fila física del registro, ya autorizada */
    private function requireEditAccessToRow(string $entityType, string $id, UserContext $actor): array
    {
        $meta = $this->entities->get($entityType);
        $predicate = $this->requireAccess($actor, $entityType, Action::Edit);

        $row = $this->gateway->fetchRow($meta->table, $id, $predicate->where);
        if ($row === null) {
            throw new AccessDeniedException($entityType, Action::Edit, $id);
        }

        if ($this->scopeResolver->rolesWithAccessToRow($actor, $entityType, Action::Edit, $row) === []) {
            throw new AccessDeniedException($entityType, Action::Edit, $id);
        }

        return $row;
    }

    /**
     * Two different questions govern assignedUserId, and both have to be
     * answered:
     *
     *   - MAY the actor touch the field at all? That is field security, and
     *     RowMapper::toColumns() already resolved it.
     *   - To WHOM may they point it? That is the role-level Assignment
     *     permission, and it is this method.
     *
     * Assigning to oneself is always allowed - that is precisely what the
     * most restrictive value, 'no', means. And since an unset permission
     * grants nothing, a role that never mentions assignment can only
     * self-assign, which is the intended default.
     */
    private function assertMayAssign(?string $targetUserId, UserContext $actor): void
    {
        if ($targetUserId === null || $targetUserId === $actor->userId) {
            return;
        }

        $permission = $this->globalPermissions->resolve($actor, GlobalPermission::Assignment);

        if ($permission === GlobalPermissionValue::All) {
            return;
        }

        if ($permission === GlobalPermissionValue::Team) {
            $shared = array_intersect(
                $this->permissions->findUserTeamIds($targetUserId),
                $actor->teamIds,
            );

            if ($shared !== []) {
                return;
            }
        }

        throw new AssignmentNotAllowedException($targetUserId);
    }

    /**
     * Resolves the scope, and refuses before touching the database when the
     * actor has no access at all. "No rows matched" and "you may not do this
     * at all" are different answers and only the second is an exception.
     */
    private function requireAccess(UserContext $actor, string $entityType, Action $action): ScopePredicate
    {
        $predicate = $this->scopeResolver->resolve($actor, $entityType, $action);

        if ($predicate->noAccess) {
            throw new AccessDeniedException($entityType, $action);
        }

        return $predicate;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function maskRows(EntityMeta $meta, array $rows, UserContext $actor, Action $action): array
    {
        // One query for every row's teams instead of one per row: the mask
        // is computed per row by design, but that must not mean an N+1.
        if ($meta->supportsTeamScope && $rows !== []) {
            $this->permissions->warmRecordTeamIds(
                $meta->name,
                array_values(array_filter(array_column($rows, 'id'))),
            );
        }

        $masked = [];
        foreach ($rows as $row) {
            $payload = $this->maskRow($meta, $row, $actor, $action);
            if ($payload !== null) {
                $masked[] = $payload;
            }
        }

        return $masked;
    }

    /** @return array<string, mixed>|null */
    private function maskRow(EntityMeta $meta, array $row, UserContext $actor, Action $action): ?array
    {
        $rolesWithAccess = $this->scopeResolver->rolesWithAccessToRow($actor, $meta->name, $action, $row);

        // The predicate already filtered the query, so this should not
        // happen; if it ever does, the row is dropped rather than returned
        // unmasked. Failing closed is the only safe direction here.
        if ($rolesWithAccess === []) {
            return null;
        }

        return $this->mapper->toPayload(
            $meta,
            $row,
            $this->fieldSecurity->readableFields($rolesWithAccess, $meta->name),
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: array<string, mixed>, 1: array<int, string>|null}
     */
    private function extractTeams(array $payload): array
    {
        if (!array_key_exists(self::TEAMS_KEY, $payload)) {
            return [$payload, null];
        }

        $teams = $payload[self::TEAMS_KEY];
        unset($payload[self::TEAMS_KEY]);

        if (!is_array($teams)) {
            throw new \InvalidArgumentException('"teams" must be an array of team ids.');
        }

        return [$payload, array_values(array_map('strval', $teams))];
    }

    /**
     * @param array<int, string>|null $requested
     * @return array<int, string>|null null means "leave the record's teams alone"
     */
    private function resolveTeams(
        EntityMeta $meta,
        ?array $requested,
        UserContext $actor,
        ScopePredicate $predicate,
        bool $inheritWhenAbsent,
    ): ?array {
        if (!$meta->supportsTeamScope) {
            if ($requested !== null && $requested !== []) {
                throw new FieldNotAllowedException($meta->name, self::TEAMS_KEY);
            }

            return null;
        }

        if ($requested === null) {
            // On create, teams are inherited from the actor. On update,
            // saying nothing about teams must leave them exactly as they
            // were - silently reassigning them to the editor's teams would
            // quietly move records out of other people's sight.
            if (!$inheritWhenAbsent) {
                return null;
            }

            return $actor->teamIds === [] ? null : $actor->teamIds;
        }

        // The field permission says WHETHER the actor may touch teams; the
        // action's access level says WHICH values are within reach. Without
        // 'all', a record can only be handed to teams the actor belongs to -
        // otherwise they could push it out of their own sight, or into
        // someone else's.
        if (!$predicate->fullAccess) {
            foreach ($requested as $teamId) {
                if (!in_array($teamId, $actor->teamIds, true)) {
                    throw new TeamOutOfScopeException($teamId);
                }
            }
        }

        return $requested;
    }

    /**
     * With fullAccess the predicate carries the roles that granted it;
     * those are the roles the field mask must be computed from.
     *
     * @return array<int, string>
     */
    private function rolesGrantingFullAccess(ScopePredicate $predicate): array
    {
        return $predicate->contributingRoleIds;
    }

    /**
     * Rechaza el guardado si un campo que una dependencia vuelve obligatorio
     * quedó vacío. En un alta se exige todo lo obligatorio; en una edición,
     * solo lo que este cambio vuelve obligatorio o lo que el cliente tocó
     * (así un registro antiguo que no cumple no bloquea ediciones ajenas). Un
     * campo que el actor no puede editar no se le exige: no podría llenarlo.
     *
     * @param array<int, string> $editable
     * @param array<string, mixed> $columns Columnas que se van a escribir
     * @param ?array<string, mixed> $row Fila actual (null en un alta)
     * @param ?array{0: DependencyState, 1: array<string, mixed>} $previous Estado antes del cambio y cambios recibidos (solo en una edición)
     */
    private function assertConditionalRequired(EntityMeta $meta, DependencyState $state, array $editable, array $columns, ?array $row, ?array $previous): void
    {
        foreach ($meta->fieldDependencies as $rule) {
            if ($rule->effect !== DependencyEffect::Required || !$state->isRequired($rule->targetField)) {
                continue;
            }

            if (!in_array($rule->targetField, $editable, true) || $state->isReadOnly($rule->targetField)) {
                continue;
            }

            if ($previous !== null && $previous[0]->isRequired($rule->targetField) && !array_key_exists($rule->targetField, $previous[1])) {
                continue;
            }

            $field = $meta->fieldByLogicalName($rule->targetField);
            if ($field === null) {
                continue;
            }

            $value = array_key_exists($field->column, $columns) ? $columns[$field->column] : ($row[$field->column] ?? null);
            if (ValueComparator::isEmpty($value)) {
                throw new ConditionalRequiredFieldException($meta->name, $rule->targetField, $rule->controllerField, $rule->operator, $rule->values);
            }
        }
    }

    /**
     * Un registro con botones de acción no cambia la acción elegida: una vez
     * respondido, la respuesta queda. Regla de negocio, igual para la
     * pantalla, la API y las reglas automáticas.
     *
     * @param array<string, mixed> $columns Columnas que se van a escribir
     * @param ?array<string, mixed> $row Fila actual (null en un alta)
     */
    /**
     * Who may answer an action button is written next to the button (see
     * ActionAudience), however the write arrives (screen, API). Offering the
     * buttons is not answering them: the system actor (the rules) is exempt.
     * A button offered before audiences existed carries none, and keeps
     * needing the role permission `actionAnswer`.
     *
     * Nobody but an administrator may change a button's audience, and an
     * answer may change nothing but which button is chosen.
     *
     * @param array<string, mixed> $columns
     * @param array<string, mixed> $row
     */
    private function assertMayAnswer(EntityMeta $meta, array $columns, array $row, UserContext $actor, bool $answering): void
    {
        if ($actor->userId === SystemRecords::USER_ID) {
            return;
        }

        $deny = static fn (): never => throw new AccessDeniedException($meta->name, Action::Edit, (string) ($row['id'] ?? ''));
        $hasPermission = fn (): bool => $this->globalPermissions->grants($actor, GlobalPermission::ActionAnswer);

        foreach ($meta->fields as $field) {
            if ($field->matrixActions && array_key_exists($field->column, $columns)) {
                $beforeRows = MatrixValue::decode($row[$field->column] ?? null);
                $afterRows = MatrixValue::decode($columns[$field->column]);

                if (!$actor->isPlatformAdmin && ActionAudience::byCode($beforeRows) !== ActionAudience::byCode($afterRows)) {
                    $deny();
                }
                if ($answering && !$actor->isPlatformAdmin && $this->buttonIdentity($beforeRows) !== $this->buttonIdentity($afterRows)) {
                    $deny();
                }

                $before = MatrixValue::selectedCode($beforeRows);
                $after = MatrixValue::selectedCode($afterRows);
                if ($after !== null && $after !== $before) {
                    $who = ActionAudience::byCode($afterRows)[$after] ?? null;
                    if (!($who !== null ? ActionAudience::allows($actor, $who) : $hasPermission())) {
                        $deny();
                    }
                }
            }
        }
    }

    /**
     * What identifies a button apart from its choice: code, label and audience.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{string, string, ?string}>
     */
    private function buttonIdentity(array $rows): array
    {
        return array_map(static fn (array $r): array => [
            (string) ($r[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_CODE] ?? ''),
            (string) ($r[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_LABEL] ?? ''),
            is_string($r[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_WHO] ?? null) ? $r[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_WHO] : null,
        ], $rows);
    }

    private function assertActionResponse(EntityMeta $meta, array $columns, ?array $row, UserContext $actor): void
    {
        foreach ($meta->fields as $matrix) {
            // Una matriz de botones de acción: la acción elegida no cambia una vez elegida.
            if (!$matrix->matrixActions || !array_key_exists($matrix->column, $columns)) {
                continue;
            }
            $before = MatrixValue::selectedCode(MatrixValue::decode($row[$matrix->column] ?? null));
            $after = MatrixValue::selectedCode(MatrixValue::decode($columns[$matrix->column]));
            // Una regla (el actor Sistema) puede reiniciar los botones, es decir
            // dejarlos sin ninguna elegida, para volver a ofrecerlos; una persona
            // nunca puede deshacer ni cambiar su respuesta.
            if ($after === null && $actor->userId === SystemRecords::USER_ID) {
                continue;
            }
            if ($before !== null && $after !== $before) {
                throw new InvalidActionResponseException($matrix->logicalName, InvalidActionResponseException::ALREADY_ANSWERED);
            }
        }
    }

    /**
     * Runs the entity's whole computed-field script (EntityMeta::$formula)
     * - one script sets as many fields as it wants, not one expression per
     * field (Cristian's own correction to the first cut of this feature:
     * a form per field does not stay maintainable as an entity grows).
     * The SAME script runs for both create() and update() (B032) - hasta
     * entonces habia un script separado por evento
     * (formulaOnCreate/formulaOnUpdate); Cristian pidio sacar la opcion
     * "al crear" y que una formula corra siempre, sin duplicarla en dos
     * cajas. Overwrites, in $columns, every field the script assigned -
     * unconditionally: whatever a client sent for that field (if
     * anything, and if its role even let it through toColumns()) never
     * survives this call. $recordSource is read-only context for the
     * script (translated to logical names first) and is never itself
     * written back - only the columns the script actually assigned are.
     *
     * @param array<string, mixed> $columns Physical column => value, about to be written
     * @param array<string, mixed> $recordSource Physical column => value, the fullest known view of the row for this event
     * @return array<string, mixed>
     */
    private function applyComputedFields(EntityMeta $meta, array $columns, array $recordSource): array
    {
        $script = $meta->formula;
        if ($script !== null) {
            $record = $this->logicalRecordFrom($meta, $recordSource);
            $computed = $this->formulas->evaluate($script, $meta, $record);

            foreach ($computed as $logicalName => $value) {
                $field = $meta->fieldByLogicalName($logicalName);
                // validate() ya garantizo que cada nombre del script es un
                // campo real al momento de guardarlo - este chequeo es
                // defensivo nada mas, nunca deberia disparar en la practica.
                if ($field !== null) {
                    $columns[$field->column] = $value;
                }
            }
        }

        return $this->applyFieldCalculations($meta, $columns, $recordSource);
    }

    /**
     * Un campo de solo lectura con una expresión propia (por ejemplo el
     * monto convertido de un campo Moneda) se calcula en cada guardado a
     * partir del resto del registro. Para un campo editable la misma
     * expresión es solo un valor por defecto del alta (evaluatedDefaults()).
     *
     * @param array<string, mixed> $columns
     * @param array<string, mixed> $recordSource
     * @return array<string, mixed>
     */
    private function applyFieldCalculations(EntityMeta $meta, array $columns, array $recordSource): array
    {
        if ($this->expressions === null) {
            return $columns;
        }

        $calculated = array_filter(
            $meta->fields,
            static fn (FieldDefinition $f): bool => $f->readOnly && $f->defaultExpression !== null && $f->defaultExpression !== '',
        );
        if ($calculated === []) {
            return $columns;
        }

        $record = $this->logicalRecordFrom($meta, [...$recordSource, ...$columns]);
        foreach ($calculated as $field) {
            $value = $this->expressions->evaluateExpression($field->defaultExpression, $meta, $record);
            $columns[$field->column] = $value;
            $record[$field->logicalName] = $value;
        }

        return $columns;
    }

    /**
     * Physical row -> logical array, no masking - the formula author
     * already has admin-level visibility of the schema by definition (they
     * are the one who wrote the formula), so this is a plain translation,
     * not a second field-security decision. Deliberately separate from
     * RowMapper::toPayload(), which DOES mask: that method's contract is
     * "what THIS actor may see", and a formula's inputs are not that.
     *
     * Bug reportado por Cristian, verbatim: al crear un registro de
     * SimulacionCredito con "gastoAdministrativo" (un campo NO requerido)
     * afuera del layout de alta, la fórmula reventaba con
     * `Variable "gastoAdministrativo" is not valid`. Antes, este método
     * solo agregaba una clave lógica cuando la columna física YA estaba
     * presente en $physicalRow (`array_key_exists`) - y en create(),
     * $physicalRow es $columns, que RowMapper::toColumns() arma únicamente
     * a partir de lo que el cliente mandó (más los "Requerido" ausentes,
     * vía enforceMissingRequired). Un campo opcional que el layout nunca
     * pone en el formulario JAMÁS llega a $data, así que su columna nunca
     * llega a $columns, así que su nombre lógico terminaba faltando del
     * todo en $record - y Symfony\ExpressionLanguage no trata una
     * variable ausente como null, revienta con SyntaxError al evaluar
     * cualquier expresión que la mencione. En update(), este bug nunca
     * podía pasar: $recordSource ahí es `[...$row, ...$columns]`, y $row
     * (la fila completa ya existente) siempre trae todas sus columnas,
     * aunque sea en null. Corregido para que create() tenga la MISMA
     * garantía: cada campo de la entidad aparece siempre en $record, con
     * null como valor por defecto en vez de faltar del todo - un campo
     * ausente y uno explícitamente null ahora se comportan igual para
     * cualquier fórmula, que es lo que ya asumía el ternario de guarda de
     * B036 (`related(...) ? ... : null`) sin que nadie lo hubiera puesto
     * a prueba con un campo faltante del todo, solo con uno presente pero
     * vacío.
     *
     * @param array<string, mixed> $physicalRow
     * @return array<string, mixed>
     */
    private function logicalRecordFrom(EntityMeta $meta, array $physicalRow): array
    {
        $record = [];
        foreach ($meta->fields as $field) {
            $record[$field->logicalName] = $physicalRow[$field->column] ?? null;
        }

        return $record;
    }
}
