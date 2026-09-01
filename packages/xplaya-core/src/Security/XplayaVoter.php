<?php

declare(strict_types=1);

namespace Xplaya\Core\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Xplaya\Core\Access\Contract\ScopeResolverInterface;
use Xplaya\Core\Access\Permission\Action;

/**
 * Exposes the permission engine through Symfony's own security contract, so
 * that #[IsGranted], denyAccessUnlessGranted() and is_granted() in Twig all
 * answer from OUR role matrix. The engine stops being bespoke and becomes
 * something the rest of the ecosystem can talk to (docs/07 §4).
 *
 * Note what this voter does NOT do: decide which rows a listing may return.
 * A voter sees one subject at a time, so using it to filter a list means
 * loading everything first. That half is ScopeResolver::resolve(), which
 * produces a SQL predicate - and it is the half no framework solves for us.
 *
 * Symfony's default 'affirmative' strategy - one granting voter is enough -
 * is the same union-of-roles semantics the engine already implements.
 */
final class XplayaVoter extends Voter
{
    public function __construct(
        private readonly ScopeResolverInterface $scopeResolver,
        private readonly UserContextFactory $userContexts,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof RecordReference
            && Action::tryFrom($attribute) !== null;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        \assert($subject instanceof RecordReference);

        $rolesWithAccess = $this->scopeResolver->rolesWithAccessToRow(
            $this->userContexts->fromToken($token),
            $subject->entityType,
            Action::from($attribute),
            $subject->row,
        );

        return $rolesWithAccess !== [];
    }
}
