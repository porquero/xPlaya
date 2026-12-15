<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Dashboard\InvalidReportingConfigException;
use Xplaya\Core\Access\Dashboard\Report;
use Xplaya\Core\Access\Dashboard\ReportPlacement;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Admin\ReportPlacementAdministrator;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\ReportFormParser;

/**
 * GET/POST /admin/reports/new and /admin/reports/{id}/edit - one screen for
 * both. A new report starts by choosing the entity (the fields of the form are
 * the fields of that entity), then shows the whole form. The form is guided by
 * the type of chart; what the chart cannot use is ignored when it is saved.
 *
 * What the administrator typed is shown again, with every problem found, when
 * the report is refused.
 */
#[AsController]
final class ReportFormPageController
{
    /** The kinds of chart, in the order they are offered, with what each one is for. */
    public const CHART_LABELS = [
        'kpi' => 'Indicador (KPI)',
        'bar' => 'Barras',
        'stackedBar' => 'Barras apiladas',
        'line' => 'Líneas',
        'pie' => 'Circular',
        'radar' => 'Radar',
        'list' => 'Tabla de registros',
    ];

    public const FUNCTION_LABELS = [
        'count' => 'Conteo (COUNT)',
        'sum' => 'Suma (SUM)',
        'avg' => 'Promedio (AVG)',
        'avgMinutes' => 'Promedio de minutos entre dos fechas',
        'ratio' => 'Razón (numerador / denominador)',
    ];

    public const FORMAT_LABELS = [
        'number' => 'Número',
        'currency' => 'Moneda base',
        'percent' => 'Porcentaje',
    ];

    public const GRANULARITY_LABELS = [
        'day' => 'Día',
        'week' => 'Semana',
        'month' => 'Mes',
        'year' => 'Año',
    ];

    public function __construct(
        private readonly ReportAdministrator $reports,
        private readonly ReportPlacementAdministrator $placements,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Labels $labels,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/reports/new', name: 'xplaya_admin_report_new', methods: ['GET', 'POST'], defaults: ['id' => null])]
    #[Route(path: '/admin/reports/{id}/edit', name: 'xplaya_admin_report_edit', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request, ?string $id): Response
    {
        $existing = null;
        if ($id !== null) {
            try {
                $existing = $this->reports->find($id);
            } catch (\LogicException $e) {
                throw new NotFoundHttpException($e->getMessage());
            }
        }

        $entityName = $existing->entityName ?? trim((string) ($request->isMethod('POST') ? $request->request->get('entityName', '') : $request->query->get('entity', '')));
        if ($entityName !== '' && !$this->entities->has($entityName)) {
            throw new NotFoundHttpException(sprintf('No existe la entidad "%s".', $entityName));
        }

        if (!$request->isMethod('POST')) {
            return $this->render($entityName, ReportFormParser::formFrom($existing), [], $existing);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_report_form', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $form = ReportFormParser::formFromPost($request->request->all());

        try {
            $definition = ReportFormParser::definitionFrom($request->request->all(), $this->entities->get($entityName));
            if ($existing === null) {
                $newId = $this->reports->create($form['name'], $entityName, $definition);
                $request->getSession()->getFlashBag()->add('success', 'Informe creado.');

                return new RedirectResponse($this->router->generate('xplaya_admin_report_edit', ['id' => $newId]));
            }

            $this->reports->update($existing->id, $form['name'], $definition);
            $request->getSession()->getFlashBag()->add('success', 'Informe guardado.');

            return new RedirectResponse($this->router->generate('xplaya_admin_report_edit', ['id' => $existing->id]));
        } catch (InvalidReportingConfigException $e) {
            return $this->render($entityName, $form, $e->issues, $existing, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * @param array<string, mixed> $form
     * @param list<string> $issues
     */
    private function render(string $entityName, array $form, array $issues, ?Report $existing, int $status = Response::HTTP_OK): Response
    {
        $entityNames = array_keys($this->entities->all());
        sort($entityNames, SORT_NATURAL | SORT_FLAG_CASE);

        return new Response($this->twig->render('@XplayaCore/admin/reports/form.html.twig', [
            'form' => $form,
            'issues' => $issues,
            'existing' => $existing,
            'entityName' => $entityName,
            'entities' => array_map(fn (string $name): array => ['name' => $name, 'label' => $this->labels->entity($name)], $entityNames),
            'fields' => $entityName === '' ? [] : $this->fieldsOf($entityName),
            'charts' => self::CHART_LABELS,
            'functions' => self::FUNCTION_LABELS,
            'formats' => self::FORMAT_LABELS,
            'maxMeasures' => ReportFormParser::MEASURE_SLOTS,
            'maxFilters' => ReportFormParser::FILTER_SLOTS,
            'granularities' => self::GRANULARITY_LABELS,
            'placements' => $existing === null ? [] : $this->placementRows($existing),
            'placementTargets' => $existing === null ? [] : $this->placementTargets($existing),
            'placementTokens' => ['add' => $this->csrfTokenManager->getToken('xplaya_admin_report_placement_add')->getValue(), 'delete' => $this->csrfTokenManager->getToken('xplaya_admin_report_placement_delete')->getValue()],
            'limits' => ['groups' => ReportAdministrator::MAX_GROUPS, 'rows' => ReportAdministrator::MAX_LIST_ROWS],
        ]), $status);
    }

    /**
     * Where the report can be placed, as the options of one list: inside the records
     * of every entity the report's entity relates to (above or to the right of the
     * detail) and above the list of any entity.
     *
     * @return list<array{group: string, options: list<array{value: string, label: string}>}>
     */
    private function placementTargets(Report $report): array
    {
        $related = [];
        foreach ($this->reports->contextEntities($report) as $name) {
            $related[] = ['value' => ReportPlacement::ABOVE_DETAIL . '|' . $name, 'label' => $this->labels->entity($name)];
        }
        $beside = [];
        foreach ($this->reports->contextEntities($report) as $name) {
            $beside[] = ['value' => ReportPlacement::RIGHT_OF_DETAIL . '|' . $name, 'label' => $this->labels->entity($name)];
        }
        $lists = [];
        foreach ($this->entities->all() as $name => $unused) {
            $lists[] = ['value' => ReportPlacement::ABOVE_LIST . '|' . $name, 'label' => $this->labels->entity($name)];
        }
        usort($lists, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return array_values(array_filter([
            ['group' => 'Sobre el detalle de un registro', 'options' => $related],
            ['group' => 'A la derecha de un registro', 'options' => $beside],
            ['group' => 'Sobre el listado', 'options' => $lists],
        ], static fn (array $group): bool => $group['options'] !== []));
    }

    /** @return list<array{id: string, where: string}> */
    private function placementRows(Report $report): array
    {
        $rows = [];
        foreach ($this->placements->forReport($report->id) as $placement) {
            $rows[] = [
                'id' => $placement->id,
                'where' => match ($placement->destination) {
                    ReportPlacement::ABOVE_DETAIL => 'Sobre el detalle de ',
                    ReportPlacement::RIGHT_OF_DETAIL => 'A la derecha de un registro de ',
                    default => 'Sobre el listado de ',
                } . $this->labels->entity($placement->entityName),
            ];
        }

        return $rows;
    }

    /**
     * What a report may name on this entity: every visible field, with its label
     * and what it can be used for (summed, cut into periods).
     *
     * @return list<array{name: string, label: string, numeric: bool, date: bool}>
     */
    private function fieldsOf(string $entityName): array
    {
        $fields = [];
        foreach ($this->entities->get($entityName)->fields as $field) {
            if ($field->visibility === FieldVisibility::Internal || $field->visibility === FieldVisibility::Deprecated) {
                continue;
            }

            $fields[] = [
                'name' => $field->logicalName,
                'label' => $this->labels->field($entityName, $field->logicalName),
                'numeric' => $field->type === FieldType::Int || $field->type === FieldType::Decimal,
                'date' => $field->type === FieldType::Date || $field->type === FieldType::DateTime,
            ];
        }

        usort($fields, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $fields;
    }
}
