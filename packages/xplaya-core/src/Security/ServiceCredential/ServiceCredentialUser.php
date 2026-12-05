<?php

declare(strict_types=1);

namespace Xplaya\Core\Security\ServiceCredential;

use Symfony\Component\Security\Core\User\UserInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Security\XplayaUserInterface;

/**
 * The first real implementer of XplayaUserInterface (until now only the
 * interface and its factory existed). Wraps a resolved
 * service credential so it can travel through Symfony's own token/user
 * machinery: ApiTokenHandler builds one of these, Symfony wraps it in a
 * TokenInterface, and UserContextFactory::fromToken() - already built,
 * unmodified by this - turns it into the engine's UserContext.
 *
 * A service credential has no team membership with business meaning
 * and its Symfony-level role is a constant: nothing
 * here reads Symfony roles for authorization, only our own
 * getXplayaRoleIds() does (via XplayaVoter and ScopeResolver). getRoles()
 * exists solely because UserInterface requires it.
 */
final class ServiceCredentialUser implements UserInterface, XplayaUserInterface
{
    /** @param array<int, string> $roleIds xPlaya role ids from user_role, not Symfony roles. */
    public function __construct(
        private readonly string $userId,
        private readonly array $roleIds,
    ) {
    }

    public function getXplayaUserId(): string
    {
        return $this->userId;
    }

    public function getXplayaRoleIds(): array
    {
        return $this->roleIds;
    }

    public function getXplayaTeamIds(): array
    {
        return [];
    }

    public function getXplayaUserType(): UserType
    {
        return UserType::Service;
    }

    public function isXplayaPlatformAdmin(): bool
    {
        return false;
    }

    /** @return array<int, string> */
    public function getRoles(): array
    {
        return ['ROLE_API'];
    }

    public function eraseCredentials(): void
    {
        // No credential is ever held on this object - the verifier hash
        // lives in ApiTokenHandler's lookup, never here.
    }

    public function getUserIdentifier(): string
    {
        return $this->userId;
    }
}
