<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;

/**
 * Grants or revokes the administrator flag (User.isAdmin) from the user form.
 *
 * Only an administrator reaches this (the caller has already required it),
 * and three things are refused on purpose: a service credential can never be
 * an administrator, nobody removes their own privilege, and the last
 * administrator cannot be demoted - otherwise the platform could be left
 * with nobody able to manage it.
 */
final class UserAdminAssignment
{
    public function __construct(private readonly HumanUserGatewayInterface $humanUsers)
    {
    }

    /**
     * @return string|null a notice to show the user, or null when nothing changed
     */
    public function apply(string $userId, string $userType, bool $wanted, string $actorUserId): ?string
    {
        if ($userType !== 'regular') {
            return $wanted ? 'El privilegio de administrador no se aplicó: solo los usuarios de tipo "Regular" pueden ser administradores.' : null;
        }

        if ($this->humanUsers->isAdmin($userId) === $wanted) {
            return null;
        }

        if (!$wanted) {
            if ($userId === $actorUserId) {
                return 'No puedes quitarte a ti mismo el privilegio de administrador.';
            }
            if ($this->humanUsers->countAdmins() <= 1) {
                return 'No se quitó el privilegio: debe quedar al menos un administrador.';
            }
        }

        $this->humanUsers->setAdmin($userId, $wanted);

        return $wanted ? 'Usuario marcado como administrador.' : 'Se quitó el privilegio de administrador.';
    }
}
