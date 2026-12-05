<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Security\UserContextFactory;

/**
 * Who may lock and unlock records by hand: an administrator, or a role with
 * the global `lockRecord` permission. Hiding the button is only comfort; the
 * lock controllers ask this again on the server.
 */
final class RecordLockAccess
{
    public function __construct(
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly AuthorizationCheckerInterface $authorization,
        private readonly GlobalPermissionResolver $globalPermissions,
    ) {
    }

    public function canLock(): bool
    {
        try {
            $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        } catch (\LogicException) {
            return false;
        }

        return $this->authorization->isGranted('ROLE_ADMIN')
            || $this->globalPermissions->grants($actor, GlobalPermission::LockRecord);
    }

    public function assertCanLock(): void
    {
        if (!$this->canLock()) {
            throw new AccessDeniedException('No tienes permiso para bloquear o desbloquear registros.');
        }
    }
}
