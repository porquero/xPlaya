<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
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
final class DbalEntityGateway implements EntityGatewayInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TableNaming $naming = new TableNaming(),
    )
    {
    }

    public function fetchRow(string $table, string $id, ?QueryFragment $scope): ?array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select($table . '.*')
            ->from($table)
            ->where($table . '.id = :recordId')
            ->andWhere($table . '.deleted = 0')
            ->setParameter('recordId', $id);

        $this->applyScope($qb, $scope);

        $row = $qb->executeQuery()->fetchAssociative();

        return $row === false ? null : $row;
    }

    public function fetchRows(string $table, ?QueryFragment $scope, array $filters, array $orderBy, int $limit, int $offset, array $searchColumns = [], ?string $searchTerm = null): array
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
        $this->applyOrder($qb, $table, $orderBy);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    public function countRows(string $table, ?QueryFragment $scope, array $filters, array $searchColumns = [], ?string $searchTerm = null): int
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($table)
            ->where($table . '.deleted = 0');

        $this->applyScope($qb, $scope);
        $this->applyFilters($qb, $table, $filters);
        $this->applySearch($qb, $table, $searchColumns, $searchTerm);

        return (int) $qb->executeQuery()->fetchOne();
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
        $this->connection->insert($table, $columns);
    }

    public function update(string $table, string $id, array $columns): void
    {
        if ($columns === []) {
            return;
        }

        $this->connection->update($table, $columns, ['id' => $id]);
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
        foreach ($orderBy as $column => $direction) {
            // Column names here always came from an entity definition, never
            // from user input - but the direction has to be constrained
            // anyway, since it cannot be a bound parameter.
            $qb->addOrderBy(
                $table . '.' . $column,
                strtolower((string) $direction) === 'desc' ? 'DESC' : 'ASC',
            );
        }
    }
}
