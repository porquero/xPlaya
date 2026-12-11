<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;


/**
 * Who may answer one action button. It is written next to the button, in the
 * "who" cell of its row, the moment a rule offers it, so editing the rule
 * later never changes who can answer a question that is already open.
 *
 * The text is one of: "admins" (only administrators), "all" (anyone who can
 * read the record) or a comma list of "role:ID" and "user:ID". Administrators
 * and the system actor can always answer.
 *
 * A button without the text at all (offered before this existed) is not
 * covered here: callers fall back to the role permission they used to need.
 */
final class ActionAudience
{
    public const ADMINS = 'admins';
    public const ALL = 'all';
    public const MAX_LENGTH = 500;

    /**
     * @param list<string> $roleIds
     * @param list<string> $userIds
     */
    public static function compose(bool $all, array $roleIds, array $userIds): string
    {
        if ($all) {
            return self::ALL;
        }

        $tokens = [];
        foreach (array_values(array_unique($roleIds)) as $id) {
            $tokens[] = 'role:' . $id;
        }
        foreach (array_values(array_unique($userIds)) as $id) {
            $tokens[] = 'user:' . $id;
        }

        return $tokens === [] ? self::ADMINS : implode(',', $tokens);
    }

    /** Whether $text is a well-formed audience. */
    public static function isValid(string $text): bool
    {
        if ($text === self::ADMINS || $text === self::ALL) {
            return true;
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            return false;
        }
        foreach (explode(',', $text) as $token) {
            if (preg_match('/^(role|user):[A-Za-z0-9_-]{1,64}$/', $token) !== 1) {
                return false;
            }
        }

        return true;
    }

    public static function allows(UserContext $actor, string $who): bool
    {
        if ($actor->userId === SystemRecords::USER_ID || $actor->isPlatformAdmin || $who === self::ALL) {
            return true;
        }
        if ($who === self::ADMINS) {
            return false;
        }

        foreach (explode(',', $who) as $token) {
            if ($token === 'user:' . $actor->userId) {
                return true;
            }
            if (str_starts_with($token, 'role:') && in_array(substr($token, 5), $actor->roleIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The audience of each button of an action matrix, by code; null where a
     * button carries none.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, ?string>
     */
    public static function byCode(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            $who = $row[Meta\MatrixColumn::ACTION_WHO] ?? null;
            $map[(string) ($row[Meta\MatrixColumn::ACTION_CODE] ?? '')] = is_string($who) && $who !== '' ? $who : null;
        }

        return $map;
    }
}
