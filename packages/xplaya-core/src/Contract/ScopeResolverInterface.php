<?php

declare(strict_types=1);

namespace Xplaya\Core\Contract;

use Xplaya\Core\Domain\Permission\Action;

/**
 * See docs/03-data-access-layer.md for the full algorithm (union of
 * predicates, never a ranking of access levels) and docs/00 for why.
 *
 * 'own' resolves against assigned_user_id, 'team' resolves against
 * entity_team - never against created_by_id, which is audit-only. See
 * docs/00 and the account/contact/task schema in docs/02.
 */
interface ScopeResolverInterface
{
    public function resolve(UserContext $actor, string $entityType, Action $action): ScopePredicate;

    /**
     * Evaluates the already-resolved predicate against ONE materialized row,
     * returning the subset of $actor->roleIds that actually grant access to
     * THAT specific row. This is the mandatory input to
     * FieldSecurityInterface - field security is never computed over the
     * actor's full role list without this filter (see docs/00).
     *
     * @param array<string, mixed> $row
     * @return array<int, string>
     */
    public function rolesWithAccessToRow(UserContext $actor, string $entityType, Action $action, array $row): array;
}
