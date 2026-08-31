<?php

declare(strict_types=1);

namespace Xplaya\Core\Contract;

use Xplaya\Core\Domain\Permission\UserType;

/**
 * The actor of an operation - a regular user or a service credential.
 *
 * Deliberately NOT a singleton or an ambient "current user": it is resolved
 * once (at the start of the request, or at the start of processing an event
 * for a service credential) and passed explicitly on every call to
 * DataAccessInterface. See docs/03-data-access-layer.md for the reasoning -
 * in short: testability, and so that a worker acting on behalf of a user
 * without an HTTP session (Phase 2's contactability addon) can build one
 * without needing a session.
 *
 * Every complementary tool, plugin or extension - including a BI/dashboard
 * tool - reaches data through a UserContext of its own (typically a service
 * credential), never with direct database credentials. See docs/00.
 */
final class UserContext
{
    /**
     * @param array<int, string> $roleIds All assigned role ids, precomputed.
     * @param array<int, string> $teamIds All team ids this user belongs to, precomputed.
     */
    public function __construct(
        public readonly string $userId,
        public readonly array $roleIds,
        public readonly array $teamIds,
        public readonly UserType $userType,
    ) {
    }

    public function isServiceCredential(): bool
    {
        return $this->userType === UserType::Service;
    }
}
