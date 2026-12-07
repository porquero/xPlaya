<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * One block of a dashboard. The dashboard only knows its place (a position on a
 * grid of 12 columns, a width and a height in rows); what the block is and shows belongs to its PanelKind,
 * which owns the shape of $config.
 *
 * @api
 */
final class DashboardPanel
{
    public const MIN_WIDTH = 1;

    public const MAX_WIDTH = 12;

    public const MIN_HEIGHT = 1;

    public const MAX_HEIGHT = 12;

    public const DEFAULT_WIDTH = 6;

    public const DEFAULT_HEIGHT = 4;

    /** @param array<string, mixed> $config */
    public function __construct(
        public readonly string $id,
        public readonly string $dashboardId,
        public readonly string $kind,
        public readonly array $config,
        public readonly int $sortOrder,
        public readonly int $width,
        public readonly int $height = self::DEFAULT_HEIGHT,
        public readonly ?int $x = null,
        public readonly ?int $y = null,
    ) {
    }
}
