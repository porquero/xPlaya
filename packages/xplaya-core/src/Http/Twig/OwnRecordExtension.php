<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Twig;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Security\UserContextFactory;

/**
 * `can_view_own_user()` for _app_layout.html.twig: the "My user" link is only
 * offered to someone who may open their own record.
 */
final class OwnRecordExtension extends AbstractExtension
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokens,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('can_view_own_user', $this->canViewOwnUser(...))];
    }

    public function canViewOwnUser(): bool
    {
        $token = $this->tokens->getToken();
        if ($token === null || $token->getUser() === null) {
            return false;
        }

        $actor = $this->userContexts->fromToken($token);

        try {
            return $this->dataAccess->find('User', $actor->userId, $actor) !== null;
        } catch (AccessException) {
            return false;
        }
    }
}
