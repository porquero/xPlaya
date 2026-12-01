<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Menu;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Security\UserContextFactory;

/**
 * Una entidad aparece en el menú solo si existe y la persona tiene algún
 * acceso de lectura sobre ella. El actor se resuelve una vez por petición.
 */
final class DataAccessEntityVisibility implements EntityVisibilityInterface
{
    private ?UserContext $actor = null;
    private bool $resolved = false;

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UserContextFactory $userContexts,
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
    ) {
    }

    public function canSee(string $entityType): bool
    {
        $actor = $this->actor();
        if ($actor === null || !$this->entities->has($entityType)) {
            return false;
        }

        return $this->dataAccess->canReadAny($entityType, $actor);
    }

    private function actor(): ?UserContext
    {
        if (!$this->resolved) {
            $this->resolved = true;
            try {
                $this->actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
            } catch (\LogicException) {
                $this->actor = null;
            }
        }

        return $this->actor;
    }
}
