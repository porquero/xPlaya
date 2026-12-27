<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Xplaya\Core\Access\Contract\ReportGatewayInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Admin\ReportPlacementAdministrator;

/**
 * The reports placed above the detail or the list of an entity, as what a
 * template needs to draw each card: its name and the URL it asks its data from.
 * A placement whose report no longer exists is left out.
 */
final class ReportStrips
{
    public function __construct(
        private readonly ReportPlacementAdministrator $placements,
        private readonly ReportGatewayInterface $reports,
        private readonly ReportAdministrator $reportAdmin,
        private readonly UrlGeneratorInterface $router,
    ) {
    }

    /**
     * The reports drawn inside the record, by the report cells of its detail
     * layout: report id => name and data URL. A report that no longer exists,
     * or that has no single relation towards this entity, is left out.
     *
     * @return array<string, array{name: string, url: string}>
     */
    public function cells(EntityMeta $meta, string $recordId): array
    {
        $cells = [];
        foreach ($meta->detailLayout->rows as $row) {
            foreach ($row->cells as $cell) {
                if (!$cell->isReport() || $cell->name === null) {
                    continue;
                }
                $report = $this->reports->find($cell->name);
                if ($report === null || $this->reportAdmin->contextFieldFor($report, $meta->name) === null) {
                    continue;
                }

                $cells[$report->id] = [
                    'name' => $report->name,
                    'url' => $this->router->generate('xplaya_report_cell_data', ['type' => $meta->name, 'id' => $recordId, 'reportId' => $report->id]),
                ];
            }
        }

        return $cells;
    }

    /** @return list<array{name: string, url: string, chart: string}> */
    public function for(string $entityName, string $destination, ?string $recordId = null): array
    {
        $strips = [];
        foreach ($this->placements->forEntity($entityName, $destination) as $placement) {
            $report = $this->reports->find($placement->reportId);
            if ($report === null) {
                continue;
            }

            $strips[] = [
                'name' => $report->name,
                'chart' => $report->definition->chart->value,
                'url' => $this->router->generate('xplaya_report_placement_data', ['id' => $placement->id] + ($recordId === null ? [] : ['recordId' => $recordId])),
            ];
        }

        return $strips;
    }
}
