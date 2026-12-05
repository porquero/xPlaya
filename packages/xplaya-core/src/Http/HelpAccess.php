<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Security\UserContextFactory;

/**
 * Who may manage the help: an administrator, or a role with the global
 * `helpManage` permission. Every screen that edits help asks this again on
 * the server; hiding a button is only comfort.
 */
final class HelpAccess
{
    public function __construct(
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly GlobalPermissionResolver $globalPermissions,
    ) {
    }

    public function actor(): ?UserContext
    {
        try {
            return $this->userContexts->fromToken($this->tokenStorage->getToken());
        } catch (\LogicException) {
            return null;
        }
    }

    public function canManage(): bool
    {
        $actor = $this->actor();
        if ($actor === null) {
            return false;
        }

        return $this->globalPermissions->grants($actor, GlobalPermission::HelpManage);
    }

    public function assertCanManage(): void
    {
        if (!$this->canManage()) {
            throw new AccessDeniedException('No tienes permiso para administrar la ayuda.');
        }
    }
}
