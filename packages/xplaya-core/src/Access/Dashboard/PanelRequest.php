<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * What the viewer asked of a panel besides "show me": the period of the
 * dashboard (both ends included, 'Y-m-d') and, in a breakdown, the groups
 * already chosen.
 *
 * @api
 */
final class PanelRequest
{
    public function __construct(
        public readonly ?string $periodFrom = null,
        public readonly ?string $periodTo = null,
        /** @var list<string> The group chosen at each step of a breakdown, outermost first. */
        public readonly array $path = [],
    ) {
    }
}
