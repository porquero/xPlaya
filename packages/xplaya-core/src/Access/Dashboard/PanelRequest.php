<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * What the viewer asked of a panel besides "show me": today only the period
 * of the dashboard (both ends included, 'Y-m-d').
 *
 * @api
 */
final class PanelRequest
{
    public function __construct(
        public readonly ?string $periodFrom = null,
        public readonly ?string $periodTo = null,
    ) {
    }
}
