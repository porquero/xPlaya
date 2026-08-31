<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Permission;

/**
 * IMPORTANT: this order is NOT a safe scale for "keep the highest one".
 * It is only a short-circuit shortcut (if some role grants All, there is no
 * need to evaluate the rest) and never a way to discard a lower level when
 * it coexists with a higher one - 'Own' and 'Team' are not nested sets in
 * general. See docs/00-decisions-and-tradeoffs.md before touching this.
 *
 * Matches EspoCRM's own access level naming (confirmed via
 * docs.espocrm.com/administration/roles-management: "yes > all > team >
 * own > no" for the merged hierarchy), except EspoCRM uses "yes"/"all"
 * interchangeably depending on the action - we keep a single 'all'.
 */
enum AccessLevel: string
{
    case No = 'no';
    case Own = 'own';
    case Team = 'team';
    case All = 'all';
}
