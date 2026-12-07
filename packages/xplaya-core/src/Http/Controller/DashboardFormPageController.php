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
use Xplaya\Core\Access\Contract\RolePermissionAdminGatewayInterface;
use Xplaya\Core\Access\Dashboard\Dashboard;
use Xplaya\Core\Access\Dashboard\DashboardLayout;
use Xplaya\Core\Access\Dashboard\DashboardPanel;
use Xplaya\Core\Access\Dashboard\InvalidReportingConfigException;
use Xplaya\Core\Access\Dashboard\PanelKindRegistry;
use Xplaya\Core\Admin\DashboardAdministrator;
use Xplaya\Core\Admin\ReportAdministrator;

/**
 * GET/POST /admin/dashboards/new and /admin/dashboards/{id}/edit - the name and
 * the roles that see the tab. Once the dashboard exists the same screen lists
 * its panels and offers to add, move and remove them (those three actions are
 * their own controllers and come back here).
 */
#[AsController]
final class DashboardFormPageController
{
    public function __construct(
        private readonly DashboardAdministrator $dashboards,
        private readonly ReportAdministrator $reports,
        private readonly RolePermissionAdminGatewayInterface $roles,
        private readonly PanelKindRegistry $kinds,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/dashboards/new', name: 'xplaya_admin_dashboard_new', methods: ['GET', 'POST'], defaults: ['id' => null])]
    #[Route(path: '/admin/dashboards/{id}/edit', name: 'xplaya_admin_dashboard_edit', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request, ?string $id): Response
    {
        $existing = null;
        if ($id !== null) {
            try {
                $existing = $this->dashboards->find($id);
            } catch (\LogicException $e) {
                throw new NotFoundHttpException($e->getMessage());
            }
        }

        if (!$request->isMethod('POST')) {
            return $this->render(['name' => $existing->name ?? '', 'roleIds' => $existing->roleIds ?? []], [], $existing);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_dashboard_form', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $form = [
            'name' => (string) $request->request->get('name', ''),
            'roleIds' => array_map('strval', $request->request->all('roleIds')),
        ];

        try {
            if ($existing === null) {
                $newId = $this->dashboards->create($form['name'], $form['roleIds']);
                $request->getSession()->getFlashBag()->add('success', 'Tablero creado. Ahora agrégale paneles.');

                return new RedirectResponse($this->router->generate('xplaya_admin_dashboard_edit', ['id' => $newId]));
            }

            $this->dashboards->update($existing->id, $form['name'], $form['roleIds']);
            $request->getSession()->getFlashBag()->add('success', 'Tablero guardado.');

            return new RedirectResponse($this->router->generate('xplaya_admin_dashboard_edit', ['id' => $existing->id]));
        } catch (InvalidReportingConfigException $e) {
            return $this->render($form, $e->issues, $existing, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * @param array{name: string, roleIds: list<string>} $form
     * @param list<string> $issues
     */
    private function render(array $form, array $issues, ?Dashboard $existing, int $status = Response::HTTP_OK): Response
    {
        $reportNames = [];
        foreach ($this->reports->all() as $report) {
            $reportNames[$report->id] = $report->name;
        }

        $panels = [];
        $cells = [];
        if ($existing !== null) {
            $all = $this->dashboards->panels($existing->id);
            foreach (DashboardLayout::resolve($all) as $placed) {
                $title = $this->titleOf($placed['panel'], $reportNames);
                $cells[] = ['id' => $placed['panel']->id, 'title' => $title, 'x' => $placed['x'], 'y' => $placed['y'], 'w' => $placed['panel']->width, 'h' => $placed['panel']->height, 'report' => $placed['panel']->kind === 'report', 'drillDown' => (bool) ($placed['panel']->config['drillDown'] ?? false), 'deleteUrl' => $this->router->generate('xplaya_admin_dashboard_panel_delete', ['panelId' => $placed['panel']->id])];
            }
            foreach ($all as $panel) {
                $panels[] = [
                    'panel' => $panel,
                    'title' => $this->titleOf($panel, $reportNames),
                    'kindLabel' => $this->kinds->has($panel->kind) ? $this->kinds->get($panel->kind)->label() : $panel->kind,
                ];
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/dashboards/form.html.twig', [
            'form' => $form,
            'issues' => $issues,
            'existing' => $existing,
            'roles' => $this->roles->listRoles(),
            'panels' => $panels,
            'cells' => $cells,
            'layoutToken' => $this->csrfTokenManager->getToken('xplaya_admin_dashboard_layout')->getValue(),
            'maxHeight' => DashboardPanel::MAX_HEIGHT,
            'defaultHeight' => DashboardPanel::DEFAULT_HEIGHT,
            'kinds' => array_map(static fn ($kind): array => ['kind' => $kind->kind(), 'label' => $kind->label()], array_values($this->kinds->all())),
            'reports' => $this->reports->all(),
            'minWidth' => DashboardPanel::MIN_WIDTH,
            'maxWidth' => DashboardPanel::MAX_WIDTH,
        ]), $status);
    }

    /**
     * What a panel is called in the list: the name of its report for a report
     * panel, the name of its kind for any other.
     *
     * @param array<string, string> $reportNames
     */
    private function titleOf(DashboardPanel $panel, array $reportNames): string
    {
        if ($panel->kind === 'report') {
            return $reportNames[(string) ($panel->config['reportId'] ?? '')] ?? '(informe borrado)';
        }

        return $this->kinds->has($panel->kind) ? $this->kinds->get($panel->kind)->label() : $panel->kind;
    }
}
