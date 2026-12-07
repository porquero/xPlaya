<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * One block of a dashboard. The dashboard only knows its place (order and a
 * width out of 12); what the block is and shows belongs to its PanelKind,
 * which owns the shape of $config.
 *
 * @api
 */
final class DashboardPanel
{
    public const MIN_WIDTH = 1;

    public const MAX_WIDTH = 12;

    /** @param array<string, mixed> $config */
    public function __construct(
        public readonly string $id,
        public readonly string $dashboardId,
        public readonly string $kind,
        public readonly array $config,
        public readonly int $sortOrder,
        public readonly int $width,
    ) {
    }
}
