<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/** Single-use links to set a new password. Only the hash of a token is stored. */
interface PasswordResetGatewayInterface
{
    /** True when a link was issued for this user in the last $seconds. */
    public function issuedSince(string $userId, int $seconds): bool;

    /** Saves a new link and voids the earlier ones of the same user. */
    public function issue(string $userId, string $tokenHash, int $lifetimeSeconds): void;

    /** The user of a link that is unused and not expired, or null. */
    public function userFor(string $tokenHash): ?string;

    /** Marks the link used; false when someone else already did. */
    public function consume(string $tokenHash): bool;
}
