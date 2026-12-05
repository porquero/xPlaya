<?php

declare(strict_types=1);

namespace Xplaya\Core\Security;

use Xplaya\Core\Access\Permission\UserType;

/**
 * What the engine needs from whatever the app calls "the logged-in user".
 * Deliberately narrow: core does not own authentication, sessions, password
 * hashing or the User entity's persistence - it only needs to know who is
 * acting, with which roles and teams. The auth module (out of scope in this
 * phase) supplies an implementation.
 */
interface XplayaUserInterface
{
    public function getXplayaUserId(): string;

    /** @return array<int, string> */
    public function getXplayaRoleIds(): array;

    /** @return array<int, string> */
    public function getXplayaTeamIds(): array;

    public function getXplayaUserType(): UserType;

    /** True only for a human user flagged as administrator (User.isAdmin). */
    public function isXplayaPlatformAdmin(): bool;
}
