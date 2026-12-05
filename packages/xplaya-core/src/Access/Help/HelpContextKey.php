<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Help;

/**
 * The name of a screen, as help refers to it: "<Entity>.<view>" with view
 * list, edit or detail ("Entity.*" covers all three), or one of the special
 * contexts that belong to no entity ("Dashboard.home").
 *
 * Creating a record and editing one are the same screen for help, so both
 * are "edit".
 */
final class HelpContextKey
{
    public const VIEWS = ['list', 'edit', 'detail'];

    public const WILDCARD = '*';

    /** The special contexts this engine ships; an instance may configure more. */
    public const DEFAULT_SPECIAL = ['Dashboard.home'];

    public static function forEntity(string $entityName, string $view): string
    {
        return $entityName . '.' . $view;
    }

    /** "Venta.edit" -> "Venta.*"; null for a special context or something that is not a key. */
    public static function wildcardOf(string $context): ?string
    {
        $parsed = self::parse($context);

        return $parsed === null || $parsed[1] === self::WILDCARD ? null : $parsed[0] . '.' . self::WILDCARD;
    }

    /** @return array{0: string, 1: string}|null [entity, view] */
    public static function parse(string $context): ?array
    {
        if (preg_match('/^([A-Za-z][A-Za-z0-9_]*)\.(list|edit|detail|\*)$/', $context, $m) !== 1) {
            return null;
        }

        return [$m[1], $m[2]];
    }
}
