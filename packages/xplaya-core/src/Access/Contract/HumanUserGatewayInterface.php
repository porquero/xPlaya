<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * The human half of `xplaya_user` (user_type = 'regular'), the counterpart
 * to ServiceCredentialGatewayInterface's machine half - same split for the
 * same reason: two different login mechanisms over one physical table.
 *
 * findActiveByEmail() and findIdByEmail() are deliberately NOT the same
 * query. Login needs "does this email belong to an active user who
 * already has a password" - a user with no password set yet must fail
 * login exactly like one that does not exist (docs/12's own reasoning for
 * ServiceCredentialGateway::findActiveBySelector(), reused here). But
 * provisioning a FIRST password for a seeded user (xplaya:user:set-password)
 * needs the opposite: find the user precisely BECAUSE they have no
 * password yet. Collapsing these into one method would make the very
 * first password-set operation indistinguishable from "no such user".
 */
interface HumanUserGatewayInterface
{
    /** @return array{id: string, name: string, email: string, passwordHash: string, isAdmin: bool}|null */
    public function findActiveByEmail(string $email): ?array;

    /** Existence check only - ignores password_hash and is_active on purpose (see class docblock). */
    public function findIdByEmail(string $email): ?string;

    /** @return array<int, string> */
    public function findRoleIds(string $userId): array;

    public function updatePasswordHash(string $userId, string $passwordHash): void;

    /**
     * Grants or revokes admin privilege (docs/17) - the ONLY writer of
     * is_admin. Deliberately its own method, never folded into a generic
     * "update user" - the same reasoning updatePasswordHash() already
     * follows for a sensitive, narrowly-scoped field.
     */
    public function setAdmin(string $userId, bool $isAdmin): void;
}
