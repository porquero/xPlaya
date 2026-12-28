<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Xplaya\Core\Access\Query\DateRange;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Contract\TransactionRunnerInterface;
use Xplaya\Core\Access\Exception\InvalidFieldValueException;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Query\QueryFragment;

/**
 * Doctrine DBAL as a parameterized query builder - never the ORM, never
 * lazy-loaded associations. Together with PdoPermissionGateway
 * this is the entire SQL surface of the engine, and the only place that is
 * allowed to hold the connection (ConnectionIsolationPass).
 *
 * The scope fragment arrives already parameterized and table-qualified from
 * ScopeResolver, and is always applied with andWhere(): there is no code
 * path here that runs a business query without it.
 */
final class DbalEntityGateway implements EntityGatewayInterface, TransactionRunnerInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TableNaming $naming = new TableNaming(),
    )
    {
    }

    public function fetchRow(string $table, string $id, ?QueryFragment $scope): ?array
    {
        $row = $this->rowQuery($table, $id, $scope)->executeQuery()->fetchAssociative();

        return $row === false ? null : $row;
    }

    public function fetchRowForUpdate(string $table, string $id, ?QueryFragment $scope): ?array
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException(
                'fetchRowForUpdate() needs an open transaction: outside one, the row lock is released '
                . 'as soon as the query returns and protects nothing.'
            );
        }

        $row = $this->rowQuery($table, $id, $scope)->forUpdate()->executeQuery()->fetchAssociative();

        return $row === false ? null : $row;
    }

    private function rowQuery(string $table, string $id, ?QueryFragment $scope): \Doctrine\DBAL\Query\QueryBuilder
    {
        $qb = $this->connection->createQueryBuilder()
            ->select($table . '.*')
            ->from($table)
            ->where($table . '.id = :recordId')
            ->andWhere($table . '.deleted = 0')
            ->setParameter('recordId', $id);

        $this->applyScope($qb, $scope);

        return $qb;
    }

    public function fetchNeighbourId(string $table, string $id, ?QueryFragment $scope, bool $newer): ?string
    {
        $createdAt = $this->connection->createQueryBuilder()
            ->select($table . '.created_at')
            ->from($table)
            ->where($table . '.id = :currentId')
            ->setParameter('currentId', $id)
            ->executeQuery()
            ->fetchOne();
        if ($createdAt === false) {
            return null;
        }

        $cmp = $newer ? '>' : '<';
        $qb = $this->connection->createQueryBuilder()
            ->select($table . '.id')
            ->from($table)
            ->where($table . '.deleted = 0')
            ->andWhere(sprintf(
                '(%1$s.created_at %2$s :neighbourCreatedAt OR (%1$s.created_at = :neighbourCreatedAt AND %1$s.id %2$s :neighbourId))',
                $table,
                $cmp,
            ))
            ->setParameter('neighbourCreatedAt', $createdAt)
            ->setParameter('neighbourId', $id)
            ->addOrderBy($table . '.created_at', $newer ? 'ASC' : 'DESC')
            ->addOrderBy($table . '.id', $newer ? 'ASC' : 'DESC')
            ->setMaxResults(1);

        $this->applyScope($qb, $scope);

        $found = $qb->executeQuery()->fetchOne();

        return $found === false ? null : (string) $found;
    }

    public function fetchRows(string $table, ?QueryFragment $scope, array $filters, array $orderBy, int $limit, int $offset, array $searchColumns = [], ?string $searchTerm = null, ?array $period = null, array $buckets = []): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select($table . '.*')
            ->from($table)
            ->where($table . '.deleted = 0')
            ->setMaxResults(max(1, $limit))
            ->setFirstResult(max(0, $offset));

        $this->applyScope($qb, $scope);
        $this->applyFilters($qb, $table, $filters);
        $this->applySearch($qb, $table, $searchColumns, $searchTerm);
        $this->applyWithin($qb, $table, $period, $buckets);
        $this->applyOrder($qb, $table, $orderBy);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    public function countRows(string $table, ?QueryFragment $scope, array $filters, array $searchColumns = [], ?string $searchTerm = null, ?array $period = null, array $buckets = []): int
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($table)
            ->where($table . '.deleted = 0');

        $this->applyScope($qb, $scope);
        $this->applyFilters($qb, $table, $filters);
        $this->applySearch($qb, $table, $searchColumns, $searchTerm);
        $this->applyWithin($qb, $table, $period, $buckets);

        return (int) $qb->executeQuery()->fetchOne();
    }

    public function aggregateRows(
        string $table,
        ?QueryFragment $scope,
        array $filters,
        ?array $period,
        ?array $group,
        ?array $series,
        array $measures,
        ?array $groupFilter,
        int $limit,
        array $buckets = [],
        ?string $excludeId = null,
    ): array {
        $qb = $this->connection->createQueryBuilder()
            ->from($table)
            ->where($table . '.deleted = 0');

        $params = [];
        $select = [];
        $groupBy = [];

        if ($group !== null) {
            $expression = $this->bucketExpression($table, $group['column'], $group['format']);
            $select[] = $expression . ' AS g';
            $groupBy[] = $expression;
        }

        if ($series !== null) {
            $expression = $this->bucketExpression($table, $series['column'], $series['format']);
            $select[] = $expression . ' AS s';
            $groupBy[] = $expression;
        }

        foreach (array_values($measures) as $i => $measure) {
            $select[] = $this->measureExpression($table, $measure, 'm' . $i, $params) . ' AS m' . $i;
        }

        $qb->select(...$select);

        $this->applyScope($qb, $scope);
        $this->applyFilters($qb, $table, $filters);

        $this->applyWithin($qb, $table, $period, $buckets);

        if ($excludeId !== null) {
            $qb->andWhere($table . '.id <> :aggExcludeId')->setParameter('aggExcludeId', $excludeId);
        }

        if ($groupFilter !== null) {
            $expression = $this->bucketExpression($table, $groupFilter['column'], $groupFilter['format']);

            if ($groupFilter['mode'] === 'in') {
                if ($groupFilter['values'] === []) {
                    $qb->andWhere('1 = 0');
                } else {
                    $qb->andWhere($expression . ' IN (:aggGroupValues)')
                        ->setParameter('aggGroupValues', $groupFilter['values'], \Doctrine\DBAL\ArrayParameterType::STRING);
                }
            } elseif ($groupFilter['values'] !== []) {
                $qb->andWhere($expression . ' NOT IN (:aggGroupValues)')
                    ->setParameter('aggGroupValues', $groupFilter['values'], \Doctrine\DBAL\ArrayParameterType::STRING);
            }
        }

        foreach ($params as $name => $value) {
            if (is_array($value)) {
                $qb->setParameter($name, $value, \Doctrine\DBAL\ArrayParameterType::STRING);
                continue;
            }

            $qb->setParameter($name, $value);
        }

        foreach ($groupBy as $expression) {
            $qb->addGroupBy($expression);
        }

        if ($group !== null) {
            if ($group['format'] !== null) {
                $qb->addOrderBy('g', 'ASC');
            } else {
                $qb->addOrderBy('m0', 'DESC')->addOrderBy('g', 'ASC');
            }
        }

        if ($series !== null) {
            $qb->addOrderBy('s', 'ASC');
        }

        if ($limit > 0) {
            $qb->setMaxResults($limit);
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Keeps the records inside a period and inside the groups already chosen in a
     * breakdown: what an aggregate counts, so the records listed for a group are
     * exactly the ones its number came from.
     *
     * @param ?array{column: string, from: ?string, to: ?string} $period
     * @param array<int, array{column: string, format: ?string, value: string}> $buckets
     */
    private function applyWithin(\Doctrine\DBAL\Query\QueryBuilder $qb, string $table, ?array $period, array $buckets): void
    {
        if ($period !== null) {
            if ($period['from'] !== null) {
                $qb->andWhere(sprintf('%s.%s >= :aggPeriodFrom', $table, $period['column']))
                    ->setParameter('aggPeriodFrom', $period['from']);
            }

            if ($period['to'] !== null) {
                $qb->andWhere(sprintf('%s.%s < :aggPeriodTo', $table, $period['column']))
                    ->setParameter('aggPeriodTo', (new \DateTimeImmutable($period['to']))->modify('+1 day')->format('Y-m-d'));
            }
        }

        foreach (array_values($buckets) as $i => $bucket) {
            $qb->andWhere($this->bucketExpression($table, $bucket['column'], $bucket['format']) . ' = :aggBucket' . $i)
                ->setParameter('aggBucket' . $i, $bucket['value']);
        }
    }

    /**
     * The bucket a record falls in for one dimension: the raw value, or a date
     * cut by a DATE_FORMAT pattern (always one of the DateGranularity
     * patterns, so it is quoted rather than bound only because a grouped
     * expression has to be identical in SELECT and GROUP BY). A record with no
     * value falls in the '' bucket instead of disappearing.
     */
    private function bucketExpression(string $table, string $column, ?string $format): string
    {
        $qualified = $table . '.' . $column;

        if ($format !== null) {
            return sprintf("COALESCE(DATE_FORMAT(%s, %s), '')", $qualified, $this->connection->quote($format));
        }

        return sprintf("COALESCE(CAST(%s AS CHAR), '')", $qualified);
    }

    /**
     * @param array{alias: string, function: string, column: ?string, filters: array<string, mixed>, denominatorFilters: array<string, mixed>} $measure
     * @param array<string, mixed> $params Collects the bound values of the conditions
     */
    private function measureExpression(string $table, array $measure, string $prefix, array &$params): string
    {
        $when = $this->conditionSql($table, $measure['filters'], $prefix . 'n', $params);

        switch ($measure['function']) {
            case 'count':
                return $when === null ? 'COUNT(*)' : sprintf('SUM(IF(%s, 1, 0))', $when);

            case 'sum':
            case 'avg':
                $aggregate = $measure['function'] === 'sum' ? 'SUM' : 'AVG';
                $value = $table . '.' . $measure['column'];

                return $when === null
                    ? sprintf('%s(%s)', $aggregate, $value)
                    : sprintf('%s(IF(%s, %s, NULL))', $aggregate, $when, $value);

            case 'avgMinutes':
                $value = sprintf('TIMESTAMPDIFF(SECOND, %s.%s, %s.%s) / 60', $table, $measure['fromColumn'], $table, $measure['column']);

                return $when === null
                    ? sprintf('AVG(%s)', $value)
                    : sprintf('AVG(IF(%s, %s, NULL))', $when, $value);

            case 'ratio':
                $denominator = $this->conditionSql($table, $measure['denominatorFilters'], $prefix . 'd', $params);

                return sprintf(
                    'SUM(IF(%s, 1, 0)) / NULLIF(SUM(IF(%s, 1, 0)), 0)',
                    $when ?? '1 = 1',
                    $denominator ?? '1 = 1',
                );
        }

        throw new \InvalidArgumentException(sprintf('Unknown measure function "%s".', $measure['function']));
    }

    /**
     * "Falls in any of these days". Comparing the column itself, not its DATE(),
     * works for dates and date-times alike and can use an index.
     *
     * @param array<int, DateRange> $ranges
     * @param array<string, mixed> $params
     */
    private function dateSql(string $column, array $ranges, string $prefix, array &$params): string
    {
        $any = [];
        foreach (array_values($ranges) as $i => $range) {
            $all = [];
            foreach (['>=' => $range->from, '<' => $range->before] as $operator => $day) {
                if ($day !== null) {
                    $name = $prefix . ($operator === '<' ? 'b' : 'f') . $i;
                    $all[] = sprintf('%s %s :%s', $column, $operator, $name);
                    $params[$name] = $day;
                }
            }
            $any[] = '(' . implode(' AND ', $all) . ')';
        }

        return '(' . implode(' OR ', $any) . ')';
    }

    /**
     * The filters as one SQL condition usable inside an expression, with its
     * values collected into $params under names starting with $prefix. Null
     * when there is nothing to test. Same value rules as applyFilters().
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $params
     */
    private function conditionSql(string $table, array $filters, string $prefix, array &$params): ?string
    {
        $parts = [];
        $i = 0;

        foreach ($filters as $column => $value) {
            $placeholder = 'agg' . $prefix . $i++;

            if (is_array($value) && reset($value) instanceof DateRange) {
                $parts[] = $this->dateSql($table . '.' . $column, $value, $placeholder, $params);
                continue;
            }

            if (is_array($value)) {
                $values = array_values(array_map(
                    static fn (mixed $item): string => is_bool($item) ? (string) (int) $item : (string) $item,
                    array_filter($value, static fn (mixed $item): bool => $item !== null),
                ));

                if ($values === []) {
                    $parts[] = '1 = 0';
                    continue;
                }

                $parts[] = sprintf('%s.%s IN (:%s)', $table, $column, $placeholder);
                $params[$placeholder] = $values;
                continue;
            }

            $parts[] = sprintf('%s.%s = :%s', $table, $column, $placeholder);
            $params[$placeholder] = is_bool($value) ? (int) $value : $value;
        }

        return $parts === [] ? null : '(' . implode(' AND ', $parts) . ')';
    }

    public function fetchRowsViaJunction(
        string $table,
        string $junctionTable,
        string $targetColumn,
        string $sourceColumn,
        string $sourceId,
        ?QueryFragment $scope,
        array $orderBy,
        int $limit,
        int $offset,
        array $extraJunctionConditions = [],
    ): array {
        $qb = $this->junctionQuery($table, $junctionTable, $targetColumn, $sourceColumn, $sourceId, $scope, $extraJunctionConditions)
            ->select($table . '.*')
            ->setMaxResults(max(1, $limit))
            ->setFirstResult(max(0, $offset));

        $this->applyOrder($qb, $table, $orderBy);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    public function countRowsViaJunction(
        string $table,
        string $junctionTable,
        string $targetColumn,
        string $sourceColumn,
        string $sourceId,
        ?QueryFragment $scope,
        array $extraJunctionConditions = [],
    ): int {
        $qb = $this->junctionQuery($table, $junctionTable, $targetColumn, $sourceColumn, $sourceId, $scope, $extraJunctionConditions)
            ->select('COUNT(*)');

        return (int) $qb->executeQuery()->fetchOne();
    }

    public function searchRows(string $table, ?QueryFragment $scope, string $column, string $term, int $limit): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select($table . '.*')
            ->from($table)
            ->where($table . '.deleted = 0')
            ->andWhere(sprintf('%s.%s LIKE :searchTerm', $table, $column))
            // Backslash is MySQL/MariaDB's default LIKE escape character -
            // escaping the term's own %, _ and \ with it (addcslashes)
            // means an explicit ESCAPE clause is not needed, and a term
            // like "50%" or "a_b" matches literally instead of as a
            // wildcard.
            ->setParameter('searchTerm', '%' . addcslashes($term, '%_\\') . '%')
            ->setMaxResults(max(1, $limit));

        $this->applyScope($qb, $scope);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    public function insert(string $table, array $columns): void
    {
        try {
            $this->connection->insert($table, self::castBooleansForStorage($columns));
        } catch (DriverException $e) {
            throw self::readableError($e, $columns);
        }
    }

    public function update(string $table, string $id, array $columns): void
    {
        if ($columns === []) {
            return;
        }

        try {
            $this->connection->update($table, self::castBooleansForStorage($columns), ['id' => $id]);
        } catch (DriverException $e) {
            throw self::readableError($e, $columns);
        }
    }

    /**
     * A text longer than its column, or a value another record already holds,
     * becomes a message about that column.
     *
     * @param array<string, mixed> $columns
     */
    private static function readableError(DriverException $e, array $columns): \Throwable
    {
        if ($e->getCode() === 1406 && preg_match("/column '([a-z0-9_]+)'/i", $e->getMessage(), $m) === 1) {
            return new InvalidFieldValueException($m[1], 'es demasiado largo.');
        }

        if ($e->getCode() === 1264 && preg_match("/column '([a-z0-9_]+)'/i", $e->getMessage(), $m) === 1) {
            return new InvalidFieldValueException($m[1], 'está fuera del rango permitido.');
        }

        if ($e->getCode() === 1062 && preg_match("/for key '([^']+)'/", $e->getMessage(), $m) === 1) {
            // The longest column named in the key: uq_user_email -> email.
            $named = array_filter(array_keys($columns), static fn (string $column): bool => $column !== 'id' && str_contains($m[1], $column));
            usort($named, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            if ($named !== []) {
                return new InvalidFieldValueException($named[0], 'tiene un valor que ya está en uso en otro registro.');
            }
        }

        return $e;
    }

    /**
     * Bug reportado en vivo por Cristian (al crear un Role dejando
     * `isSynthetic`/`grantsFullEntityAccess` sin tildar): un PHP `false`
     * llega hasta acá tal cual desde RowMapper::toColumns() (un campo
     * Bool en 'no' es simplemente `false`, nunca una cadena) porque ese
     * es el tipo lógico correcto - pero Connection::insert()/update() de
     * Doctrine, sin un array $types explícito, bindea cada valor con
     * ParameterType::STRING (ver Connection::bindParameters()), y ligar
     * un `false` PHP como STRING lo convierte en '' antes incluso de
     * llegar al driver PDO. Con la columna física `TINYINT(1) NOT NULL`
     * en modo estricto de MariaDB, eso revienta con "Incorrect integer
     * value: '' for column ...". `true` no lo sufre porque `(string) true`
     * es '1', un entero válido - por eso el bug solo aparecía al dejar el
     * checkbox SIN tildar, nunca al tildarlo.
     *
     * Ningún otro gateway de este motor pisa este problema porque todos
     * los demás (PdoRelationButtonLayoutGateway, PdoSmallListLayoutGateway,
     * RolePermissionAdminGateway, ...) escriben SQL a mano con PDO directo
     * y ya castean sus propios booleanos a int antes de bindValue/execute()
     * - acá es la única escritura del motor genérico (DataAccess::create()/
     * update(), para CUALQUIER entidad y CUALQUIER campo Bool Standard) que
     * pasaba un array crudo a un helper de conveniencia de Doctrine sin
     * castear nada, así que es el punto correcto para el fix: uno solo,
     * en el límite físico con la base, en vez de en cada llamador.
     *
     * @param array<string, mixed> $columns
     * @return array<string, mixed>
     */
    private static function castBooleansForStorage(array $columns): array
    {
        foreach ($columns as $column => $value) {
            if (is_bool($value)) {
                $columns[$column] = (int) $value;
            }
        }

        return $columns;
    }

    public function adjustNumeric(string $table, string $id, string $column, string $delta, array $alsoSet = []): void
    {
        // The D modifier: without it, `$` also matches before a trailing
        // newline, and "1\n" would pass for a plain number.
        if (preg_match('/^[+-]?\d+(?:\.\d+)?$/D', $delta) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a plain decimal number.', $delta));
        }

        $quotedColumn = $this->connection->quoteSingleIdentifier($column);

        // The delta goes through CAST ... AS DECIMAL: a bare string operand is
        // turned into a floating-point number by the database, which would
        // lose exactly the precision a DECIMAL column exists to keep.
        $assignments = [sprintf('%s = COALESCE(%s, 0) + CAST(:delta AS DECIMAL(38,10))', $quotedColumn, $quotedColumn)];
        $params = ['delta' => $delta, 'recordId' => $id];

        $i = 0;
        foreach (self::castBooleansForStorage($alsoSet) as $extraColumn => $value) {
            $placeholder = 'extra' . $i++;
            $assignments[] = sprintf('%s = :%s', $this->connection->quoteSingleIdentifier((string) $extraColumn), $placeholder);
            $params[$placeholder] = $value;
        }

        $quotedTable = $this->connection->quoteSingleIdentifier($table);
        $affected = $this->connection->executeStatement(
            sprintf('UPDATE %s SET %s WHERE id = :recordId AND deleted = 0', $quotedTable, implode(', ', $assignments)),
            $params,
        );

        // Zero affected rows is ambiguous: a missing row, or a row that already
        // held the value the statement would have written (a delta of zero).
        if ($affected === 0 && !$this->rowExists($table, $id)) {
            throw new \LogicException(sprintf('Cannot adjust "%s" on %s#%s: the row does not exist or is deleted.', $column, $table, $id));
        }
    }

    private function rowExists(string $table, string $id): bool
    {
        return $this->connection->createQueryBuilder()
            ->select('1')
            ->from($table)
            ->where('id = :recordId')
            ->andWhere('deleted = 0')
            ->setParameter('recordId', $id)
            ->executeQuery()
            ->fetchOne() !== false;
    }

    public function softDelete(string $table, string $id): void
    {
        $this->connection->update($table, ['deleted' => 1], ['id' => $id]);
    }

    public function replaceTeams(string $entityType, string $entityId, array $teamIds): void
    {
        // Unlink whatever is no longer wanted.
        $qb = $this->connection->createQueryBuilder()
            ->update($this->naming->physical('entity_team'))
            ->set('deleted', '1')
            ->where('entity_type = :entityType')
            ->andWhere('entity_id = :entityId')
            ->andWhere('deleted = 0')
            ->setParameter('entityType', $entityType)
            ->setParameter('entityId', $entityId);

        if ($teamIds !== []) {
            $qb->andWhere($qb->expr()->notIn('team_id', ':keep'))
                ->setParameter('keep', $teamIds, \Doctrine\DBAL\ArrayParameterType::STRING);
        }

        $qb->executeStatement();

        // Link what is wanted. UPDATE rather than INSERT when a row already
        // exists for the pair, even a soft-deleted one: the unique key does
        // not include `deleted`, so a blind insert would collide with the
        // tombstone of a previous unlink.
        foreach ($teamIds as $teamId) {
            $exists = (int) $this->connection->createQueryBuilder()
                ->select('COUNT(*)')
                ->from($this->naming->physical('entity_team'))
                ->where('entity_type = :entityType')
                ->andWhere('entity_id = :entityId')
                ->andWhere('team_id = :teamId')
                ->setParameters(['entityType' => $entityType, 'entityId' => $entityId, 'teamId' => $teamId])
                ->executeQuery()
                ->fetchOne();

            if ($exists > 0) {
                $this->connection->update(
                    $this->naming->physical('entity_team'),
                    ['deleted' => 0],
                    ['entity_type' => $entityType, 'entity_id' => $entityId, 'team_id' => $teamId],
                );
                continue;
            }

            $this->connection->insert($this->naming->physical('entity_team'), [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'team_id' => $teamId,
                'deleted' => 0,
            ]);
        }
    }

    public function linkViaJunction(string $junctionTable, string $sourceColumn, string $sourceId, string $targetColumn, string $targetId): void
    {
        // UPDATE rather than INSERT when a row already exists for the pair,
        // even a soft-deleted one - same tombstone-safe reasoning as
        // replaceTeams() above (the unique key does not include `deleted`,
        // so a blind insert would collide with a prior unlink's tombstone).
        $exists = (int) $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($junctionTable)
            ->where(sprintf('%s = :sourceId', $sourceColumn))
            ->andWhere(sprintf('%s = :targetId', $targetColumn))
            ->setParameters(['sourceId' => $sourceId, 'targetId' => $targetId])
            ->executeQuery()
            ->fetchOne();

        if ($exists > 0) {
            $this->connection->update($junctionTable, ['deleted' => 0], [$sourceColumn => $sourceId, $targetColumn => $targetId]);

            return;
        }

        $this->connection->insert($junctionTable, [$sourceColumn => $sourceId, $targetColumn => $targetId, 'deleted' => 0]);
    }

    public function unlinkViaJunction(string $junctionTable, string $sourceColumn, string $sourceId, string $targetColumn, string $targetId): void
    {
        $this->connection->update($junctionTable, ['deleted' => 1], [$sourceColumn => $sourceId, $targetColumn => $targetId]);
    }

    public function transactional(callable $operation): mixed
    {
        return $this->connection->transactional(static fn () => $operation());
    }

    private function junctionQuery(
        string $table,
        string $junctionTable,
        string $targetColumn,
        string $sourceColumn,
        string $sourceId,
        ?QueryFragment $scope,
        array $extraJunctionConditions,
    ): \Doctrine\DBAL\Query\QueryBuilder {
        $qb = $this->connection->createQueryBuilder()
            ->from($table)
            ->innerJoin(
                $table,
                $junctionTable,
                $junctionTable,
                sprintf('%s.%s = %s.id AND %s.deleted = 0', $junctionTable, $targetColumn, $table, $junctionTable),
            )
            ->where($table . '.deleted = 0')
            ->andWhere(sprintf('%s.%s = :junctionSourceId', $junctionTable, $sourceColumn))
            ->setParameter('junctionSourceId', $sourceId);

        foreach ($extraJunctionConditions as $column => $value) {
            $qb->andWhere(sprintf('%s.%s = :junction_%s', $junctionTable, $column, $column))
                ->setParameter('junction_' . $column, $value);
        }

        $this->applyScope($qb, $scope);

        return $qb;
    }

    private function applyScope(\Doctrine\DBAL\Query\QueryBuilder $qb, ?QueryFragment $scope): void
    {
        if ($scope === null) {
            return; // fullAccess: no row restriction, by decision of the engine - never by omission
        }

        $qb->andWhere($scope->sql);

        foreach ($scope->parameters as $name => $value) {
            $qb->setParameter($name, $value);
        }
    }

    private function applyFilters(\Doctrine\DBAL\Query\QueryBuilder $qb, string $table, array $filters): void
    {
        $i = 0;
        foreach ($filters as $column => $value) {
            $placeholder = 'filter' . $i++;

            if (is_array($value) && reset($value) instanceof DateRange) {
                $params = [];
                $qb->andWhere($this->dateSql($table . '.' . $column, $value, $placeholder, $params));
                foreach ($params as $name => $day) {
                    $qb->setParameter($name, $day);
                }
                continue;
            }

            if (is_array($value)) {
                // "One of several values". Null entries never match in SQL and
                // are dropped; an empty list matches nothing, never everything.
                $values = array_values(array_map(
                    static fn (mixed $item): string => is_bool($item) ? (string) (int) $item : (string) $item,
                    array_filter($value, static fn (mixed $item): bool => $item !== null),
                ));

                if ($values === []) {
                    $qb->andWhere('1 = 0');
                    continue;
                }

                $qb->andWhere(sprintf('%s.%s IN (:%s)', $table, $column, $placeholder))
                    ->setParameter($placeholder, $values, \Doctrine\DBAL\ArrayParameterType::STRING);
                continue;
            }

            $qb->andWhere(sprintf('%s.%s = :%s', $table, $column, $placeholder))
                ->setParameter($placeholder, $value);
        }
    }

    /**
     * OR-LIKEa $searchColumns entre si, unido con AND a todo lo demas - el
     * cuadro de busqueda de DataAccess::list(), mismo escapado de LIKE que
     * searchRows() (addcslashes para %, _ y la barra invertida, su propio
     * caracter de escape). No-op sin termino o sin columnas - nunca termina
     * siendo "coincide con todo".
     *
     * @param array<int, string> $searchColumns
     */
    private function applySearch(\Doctrine\DBAL\Query\QueryBuilder $qb, string $table, array $searchColumns, ?string $searchTerm): void
    {
        if ($searchTerm === null || trim($searchTerm) === '' || $searchColumns === []) {
            return;
        }

        $conditions = [];
        foreach ($searchColumns as $column) {
            $conditions[] = sprintf('%s.%s LIKE :searchTerm', $table, $column);
        }

        $qb->andWhere('(' . implode(' OR ', $conditions) . ')')
            ->setParameter('searchTerm', '%' . addcslashes($searchTerm, '%_\\') . '%');
    }

    private function applyOrder(\Doctrine\DBAL\Query\QueryBuilder $qb, string $table, array $orderBy): void
    {
        // Sin orden pedido: lo más reciente primero (listas y listas
        // compactas); el id desempata filas creadas en el mismo instante.
        if ($orderBy === []) {
            $qb->addOrderBy($table . '.created_at', 'DESC')
                ->addOrderBy($table . '.id', 'DESC');

            return;
        }

        foreach ($orderBy as $column => $direction) {
            // Column names here always came from an entity definition, never
            // from user input - but the direction has to be constrained
            // anyway, since it cannot be a bound parameter.
            $qb->addOrderBy(
                $table . '.' . $column,
                strtolower((string) $direction) === 'desc' ? 'DESC' : 'ASC',
            );
        }

        // Entre filas empatadas, el orden de siempre: sin esto la paginación
        // podría repetir o saltar registros.
        if (!isset($orderBy['id'])) {
            $qb->addOrderBy($table . '.created_at', 'DESC')
                ->addOrderBy($table . '.id', 'DESC');
        }
    }
}
