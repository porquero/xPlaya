<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Contract\PermissionGatewayInterface;
use Xplaya\Core\Access\Query\QueryFragment;
use Xplaya\Core\Access\Query\ScopePredicate;
use Xplaya\Core\Access\Contract\ScopeResolverInterface;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Permission\AccessLevel;
use Xplaya\Core\Access\Permission\Action;

/**
 * First real implementation of the algorithm: a union of predicates,
 * never a ranking of access levels. Ranking by "keep the highest access
 * level" would silently drop 'own' records the actor would otherwise see
 * when they also hold a 'team' role that does not happen to cover that
 * particular record.
 *
 * Rows this class receives from a caller (rolesWithAccessToRow's $row
 * argument) are RAW database rows, keyed by physical column name
 * (assigned_user_id, id, ...) - the camelCase/snake_case translation
 * happens once, at the DataAccess boundary, after ACL and field security
 * have both already been applied.
 */
final class ScopeResolver implements ScopeResolverInterface
{
    public function __construct(
        private readonly PermissionGatewayInterface $gateway,
        private readonly EntityMetaProviderInterface $entities,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function resolve(UserContext $actor, string $entityType, Action $action): ScopePredicate
    {
        $meta = $this->entities->get($entityType);

        // Read-only entities answer only to reading, whoever asks.
        if ($action !== Action::Read && ReadOnlyEntities::contains($entityType)) {
            return ScopePredicate::denied();
        }

        if ($actor->isPlatformAdmin) {
            return ScopePredicate::full([UserContext::PLATFORM_ADMIN_ROLE]);
        }

        $levelByRole = $this->effectiveLevelsByRole($actor->roleIds, $entityType, $action);

        [$allRoleIds, $ownRoleIds, $teamRoleIds] = $this->partitionByLevel($levelByRole, $meta->supportsOwnScope, $meta->supportsTeamScope);

        if ($allRoleIds !== []) {
            return ScopePredicate::full($allRoleIds);
        }

        if ($ownRoleIds === [] && $teamRoleIds === []) {
            return ScopePredicate::denied();
        }

        $terms = [];
        $parameters = [];

        // Columns are qualified with the table name, never left bare: the
        // moment this fragment is composed with a JOIN onto a junction
        // table (relate()), a bare `id` becomes ambiguous and MySQL rejects
        // the query. Qualifying here keeps the fragment safe to compose.
        $table = $meta->table;

        if ($ownRoleIds !== []) {
            $terms[] = "{$table}.assigned_user_id = :scopeActorUserId";
            $parameters['scopeActorUserId'] = $actor->userId;
        }

        if ($teamRoleIds !== [] && $actor->teamIds !== []) {
            $teamPlaceholders = [];
            foreach (array_values($actor->teamIds) as $i => $teamId) {
                $key = "scopeActorTeamId{$i}";
                $teamPlaceholders[] = ":{$key}";
                $parameters[$key] = $teamId;
            }
            $parameters['scopeEntityType'] = $entityType;
            $terms[] = "({$table}.id IN (
                SELECT entity_id FROM {$this->naming->physical('entity_team')}
                WHERE entity_type = :scopeEntityType
                  AND team_id IN (" . implode(', ', $teamPlaceholders) . ")
                  AND deleted = 0
            ))";
        }

        if ($terms === []) {
            // Only reachable if the sole contributing level was 'team' and the actor belongs to no team.
            return ScopePredicate::denied();
        }

        $contributingRoleIds = array_values(array_unique([...$ownRoleIds, ...$teamRoleIds]));

        return ScopePredicate::conditional(
            new QueryFragment('(' . implode(' OR ', $terms) . ')', $parameters),
            $contributingRoleIds,
        );
    }

    public function rolesWithAccessToRow(UserContext $actor, string $entityType, Action $action, array $row): array
    {
        $meta = $this->entities->get($entityType);

        if ($actor->isPlatformAdmin) {
            return [UserContext::PLATFORM_ADMIN_ROLE];
        }

        $levelByRole = $this->effectiveLevelsByRole($actor->roleIds, $entityType, $action);

        if ($levelByRole === []) {
            return [];
        }

        $rowTeamIds = ($meta->supportsTeamScope && isset($row['id']))
            ? $this->gateway->findRecordTeamIds($entityType, (string) $row['id'])
            : [];

        $matching = [];
        foreach ($levelByRole as $roleId => $level) {
            $matches = match ($level) {
                AccessLevel::All => true,
                AccessLevel::Own => $meta->supportsOwnScope
                    && array_key_exists('assigned_user_id', $row)
                    && $row['assigned_user_id'] !== null
                    && (string) $row['assigned_user_id'] === $actor->userId,
                AccessLevel::Team => $meta->supportsTeamScope
                    && array_intersect($rowTeamIds, $actor->teamIds) !== [],
                AccessLevel::No => false,
            };
            if ($matches) {
                $matching[] = $roleId;
            }
        }

        return $matching;
    }

    /**
     * @param array<int, string> $roleIds
     * @return array<string, AccessLevel> role_id => effective AccessLevel for this (entityType, action)
     */
    private function effectiveLevelsByRole(array $roleIds, string $entityType, Action $action): array
    {
        $levelByRole = [];
        foreach ($this->gateway->findRolePermissions($roleIds, $entityType) as $row) {
            if ($row['action'] !== $action->value) {
                continue;
            }
            $levelByRole[$row['role_id']] = AccessLevel::from($row['access_level']);
        }

        return $levelByRole;
    }

    /**
     * @param array<string, AccessLevel> $levelByRole
     * @return array{0: array<int,string>, 1: array<int,string>, 2: array<int,string>} [allRoleIds, ownRoleIds, teamRoleIds]
     */
    private function partitionByLevel(array $levelByRole, bool $supportsOwnScope, bool $supportsTeamScope): array
    {
        $all = [];
        $own = [];
        $team = [];

        foreach ($levelByRole as $roleId => $level) {
            switch ($level) {
                case AccessLevel::All:
                    $all[] = $roleId;
                    break;
                case AccessLevel::Own:
                    // A role granting 'own' on an entity that has no assigned_user_id
                    // (User/Team/Role in this phase) contributes nothing.
                    if ($supportsOwnScope) {
                        $own[] = $roleId;
                    }
                    break;
                case AccessLevel::Team:
                    if ($supportsTeamScope) {
                        $team[] = $roleId;
                    }
                    break;
                case AccessLevel::No:
                    break;
            }
        }

        return [$all, $own, $team];
    }
}
