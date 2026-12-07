<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\ReportGatewayInterface;
use Xplaya\Core\Access\Contract\ReportPlacementGatewayInterface;
use Xplaya\Core\Access\Dashboard\InvalidReportingConfigException;
use Xplaya\Core\Access\Dashboard\ReportPlacement;

/**
 * The only way a report gets placed in a strip above a detail or a list. A
 * strip above a detail needs a report tied to a record (its context field
 * points to that entity); a strip above a list shows a report with no context.
 *
 * No Symfony imports.
 */
final class ReportPlacementAdministrator
{
    public function __construct(
        private readonly ReportPlacementGatewayInterface $placements,
        private readonly ReportGatewayInterface $reports,
        private readonly EntityMetaProviderInterface $entities,
        private readonly ReportAdministrator $reportAdmin,
        private readonly IdGeneratorInterface $ids,
    ) {
    }

    /**
     * @return string The id of the new placement.
     * @throws InvalidReportingConfigException Lists every problem found.
     */
    public function add(string $reportId, string $destination, string $entityName): string
    {
        $report = $this->reports->find($reportId);
        $issues = [];

        if ($report === null) {
            $issues[] = 'Informe: ya no existe.';
        }
        if (!in_array($destination, ReportPlacement::DESTINATIONS, true)) {
            $issues[] = 'Lugar: elige sobre el detalle o sobre el listado.';
        }
        if (!$this->entities->has($entityName)) {
            $issues[] = sprintf('Entidad: "%s" no existe.', $entityName);
        }

        if ($issues === [] && $report !== null) {
            $context = $report->definition->contextField;
            if ($destination === ReportPlacement::ABOVE_DETAIL) {
                if ($context === null) {
                    $issues[] = 'Este informe no tiene un registro de contexto: sobre un detalle solo se muestra un informe que cuente lo de ese registro.';
                } elseif ($this->reportAdmin->contextTarget($this->entities->get($report->entityName), $context) !== $entityName) {
                    $issues[] = sprintf('Entidad: el contexto de este informe no apunta a "%s".', $entityName);
                }
            } elseif ($context !== null) {
                $issues[] = 'Este informe cuenta lo de un registro: sobre un listado no hay registro al que atarlo.';
            }

            foreach ($this->placements->findFor($entityName, $destination) as $other) {
                if ($other->reportId === $reportId) {
                    $issues[] = 'Este informe ya se muestra en ese lugar.';
                    break;
                }
            }
        }

        if ($issues !== []) {
            throw new InvalidReportingConfigException($issues);
        }

        $order = 0;
        foreach ($this->placements->findFor($entityName, $destination) as $other) {
            $order = max($order, $other->sortOrder + 1);
        }

        $placement = new ReportPlacement($this->ids->generate(), $reportId, $destination, $entityName, $order);
        $this->placements->insert($placement);

        return $placement->id;
    }

    /** @throws \LogicException */
    public function delete(string $id): void
    {
        $this->find($id);
        $this->placements->delete($id);
    }

    /** @throws \LogicException */
    public function find(string $id): ReportPlacement
    {
        return $this->placements->find($id) ?? throw new \LogicException(sprintf('No existe la colocación "%s".', $id));
    }

    /** @return list<ReportPlacement> */
    public function forReport(string $reportId): array
    {
        return $this->placements->findByReport($reportId);
    }

    /** @return list<ReportPlacement> */
    public function forEntity(string $entityName, string $destination): array
    {
        return $this->placements->findFor($entityName, $destination);
    }
}
