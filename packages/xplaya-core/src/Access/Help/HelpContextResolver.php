<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Help;

/**
 * Which help entries a screen offers. Pure: it takes the entries already
 * loaded, so the rules can be read in one place and tested without a base.
 *
 *   1. Active entries the person can see (an administrator, or whoever
 *      manages the help, sees every one).
 *   2. Of those, the ones that carry the exact key of the screen.
 *   3. If there are none, the ones that carry "<Entity>.*".
 *   4. In order.
 *
 * An empty answer means the help button is not shown at all.
 */
final class HelpContextResolver
{
    /**
     * @param list<HelpEntry> $entries Every non-deleted entry.
     * @param list<string>    $roleIds
     * @return list<HelpEntry> The entries the person can see at all, in order (the "all helps" list).
     */
    public function visible(array $entries, array $roleIds, bool $seesAll): array
    {
        $visible = array_values(array_filter(
            $entries,
            static fn (HelpEntry $e): bool => $e->isActive && ($seesAll || $e->visibleToRoles($roleIds)),
        ));
        usort($visible, static fn (HelpEntry $a, HelpEntry $b): int => [$a->sortOrder, $a->key] <=> [$b->sortOrder, $b->key]);

        return $visible;
    }

    /**
     * @param list<HelpEntry> $visible What visible() returned.
     * @return list<HelpEntry>
     */
    public function forContext(array $visible, string $context): array
    {
        $exact = array_values(array_filter($visible, static fn (HelpEntry $e): bool => in_array($context, $e->contexts(), true)));
        if ($exact !== []) {
            return $exact;
        }

        $wildcard = HelpContextKey::wildcardOf($context);
        if ($wildcard === null) {
            return [];
        }

        return array_values(array_filter($visible, static fn (HelpEntry $e): bool => in_array($wildcard, $e->contexts(), true)));
    }

    /**
     * The step of the entry that is done on this screen, if any: the first
     * one with the exact context, else the first one with the entity's
     * wildcard. Null when the entry is shown here only through its own
     * contexts.
     */
    public function currentStep(HelpEntry $entry, string $context): ?int
    {
        foreach ($entry->steps as $index => $step) {
            if ($step->context === $context) {
                return $index;
            }
        }

        $wildcard = HelpContextKey::wildcardOf($context);
        if ($wildcard !== null) {
            foreach ($entry->steps as $index => $step) {
                if ($step->context === $wildcard) {
                    return $index;
                }
            }
        }

        return null;
    }
}
