<?php

declare(strict_types=1);

namespace Xplaya\Core\Security\ServiceCredential;

use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Xplaya\Core\Access\Contract\ServiceCredentialGatewayInterface;

/**
 * Resolves the bearer token on the `api` firewall (docs/12 section 3) into
 * a UserBadge wrapping ServiceCredentialUser. Deliberately thin: it does
 * selector lookup + verifier check and nothing else - it does not build a
 * UserContext itself, because that job already belongs to
 * UserContextFactory::fromToken(), which runs later once Symfony has
 * wrapped whatever this returns into a TokenInterface.
 *
 * A malformed token, an unknown selector, and a wrong secret are all the
 * same outcome from the caller's side - BadCredentialsException - on
 * purpose: telling them apart in the response would tell an attacker which
 * half of a stolen or guessed token was correct.
 */
final class ApiTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private readonly ServiceCredentialGatewayInterface $credentials,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $parsed = ApiTokenCodec::parse($accessToken);
        if ($parsed === null) {
            throw new BadCredentialsException('Malformed API token.');
        }

        $credential = $this->credentials->findActiveBySelector($parsed['selector']);
        if ($credential === null) {
            throw new BadCredentialsException('Unknown or inactive API token.');
        }

        if (!ApiTokenCodec::verify($parsed['secret'], $credential['verifierHash'])) {
            throw new BadCredentialsException('Invalid API token.');
        }

        $userId = $credential['id'];
        $roleIds = $this->credentials->findRoleIds($userId);

        return new UserBadge(
            $userId,
            fn (): ServiceCredentialUser => new ServiceCredentialUser($userId, $roleIds),
        );
    }
}
