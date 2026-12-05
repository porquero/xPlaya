<?php

declare(strict_types=1);

namespace Xplaya\Core\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Xplaya\Core\Access\UserContext;

/**
 * Turns Symfony's authenticated token into the engine's UserContext.
 *
 * This is the ONLY bridge between the framework's notion of identity and
 * the engine's - which is what keeps UserContext free of any Symfony
 * dependency, and keeps it explicit rather than ambient:
 * a UserContext is built once and passed by hand from there on.
 *
 * @api
 */
final class UserContextFactory
{
    public function fromToken(?TokenInterface $token): UserContext
    {
        $user = $token?->getUser();

        if (!$user instanceof XplayaUserInterface) {
            throw new \LogicException(sprintf(
                'Cannot build a UserContext: the authenticated user must implement %s, got %s. '
                . 'A service credential must build its UserContext explicitly instead of going through a token.',
                XplayaUserInterface::class,
                get_debug_type($user),
            ));
        }

        return new UserContext(
            userId: $user->getXplayaUserId(),
            roleIds: $user->getXplayaRoleIds(),
            teamIds: $user->getXplayaTeamIds(),
            userType: $user->getXplayaUserType(),
            isPlatformAdmin: $user->isXplayaPlatformAdmin(),
        );
    }
}
