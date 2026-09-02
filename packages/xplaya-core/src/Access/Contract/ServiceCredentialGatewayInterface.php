<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Reads and provisions credentials of user_type='service' on `xplaya_user`
 * (docs/12 section 2). Lives in Access/Contract, not Security/, for a
 * mechanical reason as much as a semantic one: deptrac.yaml lets Security
 * depend on Access and lets Infrastructure depend on Access, but never lets
 * Security depend on Infrastructure directly - so this is the only layer
 * both ApiTokenHandler (Security) and its PDO implementation
 * (Infrastructure\Persistence\ServiceCredentialGateway) can share, exactly
 * the way PermissionGatewayInterface already does for the permission
 * engine.
 *
 * This resolves a token BEFORE a UserContext exists - there is no actor
 * yet, so none of this can go through DataAccess (docs/12 section 3). It
 * is one of the few things ConnectionIsolationPass allows to touch the
 * connection directly, alongside the permission engine's own gateway.
 */
interface ServiceCredentialGatewayInterface
{
    /**
     * The active, non-deleted service credential whose api_token_selector
     * matches, or null if none does - a not-found and a wrong-secret both
     * end up here as "no credential", the caller (ApiTokenHandler) does not
     * get to tell them apart.
     *
     * @return array{id: string, verifierHash: string}|null
     */
    public function findActiveBySelector(string $selector): ?array;

    /**
     * Role ids currently linked to a user via user_role (deleted = 0) -
     * same shape as what a future human user-provider would need, and
     * intentionally not scoped to service credentials only.
     *
     * @return array<int, string>
     */
    public function findRoleIds(string $userId): array;

    /**
     * Provisions a new service credential row. $id comes from
     * IdGeneratorInterface - this interface does not generate ids, the
     * same separation of concerns DataAccess already keeps.
     */
    public function insertServiceCredential(
        string $id,
        string $name,
        string $selector,
        string $verifierHash,
    ): void;

    /**
     * Looks a role up by its human-readable name, for a console command
     * that takes "Integration Service" rather than a role id on the
     * command line. Includes isSynthetic so the caller can enforce the
     * invariant is_synthetic roles are documented with (docs/02): assignable
     * only to user_type='service'.
     *
     * @return array{id: string, isSynthetic: bool}|null
     */
    public function findRoleByName(string $name): ?array;

    /**
     * Links a user to a role via user_role, re-activating a previously
     * soft-deleted link rather than inserting a duplicate - the same rule
     * DbalEntityGateway::replaceTeams() follows for entity_team, and for
     * the same reason: uq_user_role does not include `deleted`, so a blind
     * INSERT would collide with the tombstone of an old unlink (docs/02).
     */
    public function assignRole(string $userId, string $roleId): void;
}
