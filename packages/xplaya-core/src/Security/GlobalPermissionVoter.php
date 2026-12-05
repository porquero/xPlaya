<?php

declare(strict_types=1);

namespace Xplaya\Core\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Permission\GlobalPermission;

/**
 * Lets a controller or template ask for a global permission through Symfony's
 * own contract: #[IsGranted('xplaya.printTemplateManage')], is_granted(...).
 *
 * The answer comes from GlobalPermissionResolver, so a platform administrator
 * passes every one of them and any other user needs a role that holds it - one
 * rule for the whole platform instead of an "administrator or permission"
 * check written by hand at each door.
 */
final class GlobalPermissionVoter extends Voter
{
    public const PREFIX = 'xplaya.';

    public function __construct(
        private readonly GlobalPermissionResolver $permissions,
        private readonly UserContextFactory $userContexts,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject === null
            && str_starts_with($attribute, self::PREFIX)
            && GlobalPermission::tryFrom(substr($attribute, strlen(self::PREFIX))) !== null;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $permission = GlobalPermission::from(substr($attribute, strlen(self::PREFIX)));

        try {
            $actor = $this->userContexts->fromToken($token);
        } catch (\LogicException) {
            return false;
        }

        return $this->permissions->grants($actor, $permission);
    }
}
