<?php

declare(strict_types=1);

namespace Xplaya\Core\Security\Human;

use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Access\Contract\PermissionGatewayInterface;

/**
 * Resolves the `main` firewall's form login into an XplayaUser.
 * Deliberately reuses PermissionGatewayInterface::findUserTeamIds() rather
 * than adding a second team-lookup query of its own: that method already
 * is the engine's one source for "teams a USER belongs to" (as opposed to
 * findRecordTeamIds(), teams a RECORD is assigned to) - see that
 * interface's own docblock. This is Security depending on Access, the
 * only direction the architecture allows.
 */
final class HumanUserProvider implements UserProviderInterface
{
    public function __construct(
        private readonly HumanUserGatewayInterface $users,
        private readonly PermissionGatewayInterface $permissions,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $row = $this->users->findActiveByEmail($identifier);
        if ($row === null) {
            throw new UserNotFoundException(sprintf('No active user with a password set for "%s".', $identifier));
        }

        return $this->hydrate($row);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof XplayaUser) {
            throw new UnsupportedUserException(sprintf('Unsupported user class "%s".', $user::class));
        }

        // Re-read on every request that touches the session, per Symfony's
        // own guidance: a deactivated or deleted user (or one whose
        // password was just changed) is logged out on their very next
        // request, not just their next login.
        $row = $this->users->findActiveByEmail($user->getUserIdentifier());
        if ($row === null) {
            throw new UserNotFoundException(sprintf('User "%s" is no longer active.', $user->getUserIdentifier()));
        }

        return $this->hydrate($row);
    }

    public function supportsClass(string $class): bool
    {
        return $class === XplayaUser::class || is_subclass_of($class, XplayaUser::class);
    }

    /** @param array{id: string, name: string, email: string, passwordHash: string, isAdmin: bool, sessionVersion: int} $row */
    private function hydrate(array $row): XplayaUser
    {
        return new XplayaUser(
            $row['id'],
            $row['name'],
            $row['email'],
            $row['passwordHash'],
            $this->users->findRoleIds($row['id']),
            $this->permissions->findUserTeamIds($row['id']),
            $row['isAdmin'],
            $row['sessionVersion'],
        );
    }
}
