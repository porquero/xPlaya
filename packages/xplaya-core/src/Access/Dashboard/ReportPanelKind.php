<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

use Xplaya\Core\Access\Contract\ReportGatewayInterface;
use Xplaya\Core\Access\UserContext;

/**
 * The panel that shows one report. Its configuration is `reportId` (which
 * report) and `drillDown` (whether a click on the chart goes one level down).
 */
final class ReportPanelKind implements PanelKind
{
    public const KIND = 'report';

    public function __construct(
        private readonly ReportGatewayInterface $reports,
        private readonly ReportRunner $runner,
    ) {
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function label(): string
    {
        return 'Informe';
    }

    public function validate(array $config): array
    {
        $reportId = $config['reportId'] ?? null;
        if (!is_string($reportId) || $reportId === '') {
            return ['Informe: elige uno.'];
        }
        if ($this->reports->find($reportId) === null) {
            return ['Informe: el informe elegido ya no existe.'];
        }
        if (isset($config['drillDown']) && !is_bool($config['drillDown'])) {
            return ['Desglose: debe ser sí o no.'];
        }

        return [];
    }

    public function resolve(array $config, UserContext $actor, PanelRequest $request): array
    {
        $report = $this->reports->find((string) ($config['reportId'] ?? ''));
        if ($report === null) {
            return ['missing' => true];
        }

        return [
            'reportId' => $report->id,
            'name' => $report->name,
            'drillDown' => (bool) ($config['drillDown'] ?? false),
            'result' => $this->runner->run($report, $actor, $request->periodFrom, $request->periodTo),
        ];
    }

    public function template(): string
    {
        return '@XplayaCore/dashboard/_report_widget.html.twig';
    }
}
