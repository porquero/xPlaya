<?php

declare(strict_types=1);

namespace Xplaya\Core\Security\Human;

use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Security\XplayaUserInterface;

/**
 * The human counterpart to ServiceCredentialUser - the second real
 * implementer of XplayaUserInterface. HumanUserProvider builds one of
 * these from a session-authenticated login, Symfony wraps it in a
 * TokenInterface, and UserContextFactory::fromToken() - unmodified by
 * this - turns it into the engine's UserContext exactly as it already did
 * for service credentials.
 *
 * $teamIds is NOT hardcoded to [] the way ServiceCredentialUser's is: a
 * human user's team membership (user_team) is real and feeds directly
 * into ScopeResolver's 'team' scope. Getting this wrong silently breaks
 * every team-scoped permission for every human actor, with no error
 * anywhere - HumanUserProvider populates it from
 * PermissionGatewayInterface::findUserTeamIds(), the engine's own existing
 * source for this, rather than a second query of its own.
 */
final class XplayaUser implements UserInterface, PasswordAuthenticatedUserInterface, XplayaUserInterface, EquatableInterface
{
    // Declarada aparte (no promovida): así una sesión guardada antes de existir se lee como 0.
    private int $sessionVersion = 0;

    /**
     * @param array<int, string> $roleIds xPlaya role ids from user_role, not Symfony roles.
     * @param array<int, string> $teamIds xPlaya team ids from user_team.
     * @param bool $isAdmin User.isAdmin - Internal field, never settable through the
     *     generic CRUD path. Surfaced here only as Symfony's ROLE_ADMIN (see getRoles()), which is
     *     what gates the schema-administration controllers via #[IsGranted('ROLE_ADMIN')] - a
     *     separate axis from the row/field permission engine, kept intentionally distinct.
     */
    public function __construct(
        private readonly string $userId,
        private readonly string $name,
        private readonly string $email,
        private readonly ?string $passwordHash,
        private readonly array $roleIds,
        private readonly array $teamIds = [],
        private readonly bool $isAdmin = false,
        int $sessionVersion = 0,
    ) {
        $this->sessionVersion = $sessionVersion;
    }

    public function getSessionVersion(): int
    {
        return $this->sessionVersion;
    }

    /** Una sesión deja de valer si cambia la contraseña, el privilegio o se cierran las sesiones. */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $user->email === $this->email
            && $user->passwordHash === $this->passwordHash
            && $user->isAdmin === $this->isAdmin
            && $user->sessionVersion === $this->sessionVersion;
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
        return $this->teamIds;
    }

    public function getXplayaUserType(): UserType
    {
        return UserType::Regular;
    }

    public function isXplayaPlatformAdmin(): bool
    {
        return $this->isAdmin;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPassword(): ?string
    {
        return $this->passwordHash;
    }

    /** @return array<int, string> */
    public function getRoles(): array
    {
        return $this->isAdmin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
    }

    public function eraseCredentials(): void
    {
        // The hash lives only in the database, resolved fresh through
        // HumanUserProvider on every request - never mutated on this object.
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }
}
