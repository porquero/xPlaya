<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * Where each panel of a dashboard sits on the 12-column grid. A panel that was
 * never placed (it was added, or saved before panels had a position) goes after
 * the placed ones, left to right and wrapping, in its order.
 *
 * @api
 */
final class DashboardLayout
{
    /**
     * @param list<DashboardPanel> $panels In order.
     * @return list<array{panel: DashboardPanel, x: int, y: int}>
     */
    public static function resolve(array $panels): array
    {
        $placed = [];
        $bottom = 0;
        foreach ($panels as $panel) {
            if ($panel->x !== null && $panel->y !== null) {
                $placed[$panel->id] = ['panel' => $panel, 'x' => $panel->x, 'y' => $panel->y];
                $bottom = max($bottom, $panel->y + $panel->height);
            }
        }

        $x = 0;
        $y = $bottom;
        $rowHeight = 0;
        $result = [];
        foreach ($panels as $panel) {
            if (isset($placed[$panel->id])) {
                $result[] = $placed[$panel->id];
                continue;
            }
            if ($x + $panel->width > DashboardPanel::MAX_WIDTH) {
                $x = 0;
                $y += $rowHeight;
                $rowHeight = 0;
            }
            $result[] = ['panel' => $panel, 'x' => $x, 'y' => $y];
            $x += $panel->width;
            $rowHeight = max($rowHeight, $panel->height);
        }

        usort($result, static fn (array $a, array $b): int => [$a['y'], $a['x']] <=> [$b['y'], $b['x']]);

        return $result;
    }
}
