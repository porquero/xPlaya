<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Twig;

use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Xplaya\Core\Access\Contract\NotificationGatewayInterface;
use Xplaya\Core\Security\XplayaUserInterface;

/**
 * `unread_notifications()` for the bell in _app_layout.html.twig: how many
 * notices the signed-in person has not read. Counted once per request. A
 * failure (for example the notice table not created yet) shows no count
 * instead of breaking every page.
 */
final class NotificationExtension extends AbstractExtension implements ResetInterface
{
    private ?int $count = null;

    public function __construct(
        private readonly NotificationGatewayInterface $notices,
        private readonly TokenStorageInterface $tokens,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('unread_notifications', $this->unread(...))];
    }

    public function unread(): int
    {
        if ($this->count !== null) {
            return $this->count;
        }

        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof XplayaUserInterface) {
            return $this->count = 0;
        }

        try {
            return $this->count = $this->notices->countForUser($user->getXplayaUserId(), true);
        } catch (\Throwable $e) {
            $this->logger?->warning('No se pudo contar los avisos sin leer: ' . $e->getMessage());

            return $this->count = 0;
        }
    }

    public function reset(): void
    {
        $this->count = null;
    }
}
