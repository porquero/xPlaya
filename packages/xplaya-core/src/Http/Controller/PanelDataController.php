<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Dashboard\PanelKindRegistry;
use Xplaya\Core\Access\Dashboard\PanelRequest;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Admin\DashboardAdministrator;
use Xplaya\Core\Http\ReportResultPresenter;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /panels/{id}/data - what one panel shows the person who asks, as JSON.
 * Each panel is asked for separately, so a slow or failing one only affects
 * its own card. A panel is served only when its dashboard is assigned to one of
 * the viewer's roles (administrators see all); otherwise it does not exist for
 * them. Optional `from` / `to` (Y-m-d) bound the period.
 */
#[AsController]
final class PanelDataController
{
    public function __construct(
        private readonly DashboardAdministrator $dashboards,
        private readonly PanelKindRegistry $kinds,
        private readonly ReportResultPresenter $presenter,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/panels/{id}/data', name: 'xplaya_panel_data', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $id, Request $request): Response
    {
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        try {
            $panel = $this->dashboards->findPanel($id);
            $dashboard = $this->dashboards->find($panel->dashboardId);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        if (!$dashboard->isVisibleTo($actor) || !$this->kinds->has($panel->kind)) {
            throw new NotFoundHttpException('No existe el panel.');
        }

        $from = $this->date($request->query->get('from'));
        $to = $this->date($request->query->get('to'));

        $path = array_values(array_filter((array) $request->query->all('path'), static fn ($v): bool => is_string($v)));

        try {
            $data = $this->kinds->get($panel->kind)->resolve($panel->config, $actor, new PanelRequest($from, $to, $path));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (AccessException) {
            return new JsonResponse(['error' => 'Con tus permisos no puedes ver este panel.'], Response::HTTP_FORBIDDEN);
        }

        if (isset($data['result']) && is_array($data['result'])) {
            $data['result'] = $this->presenter->present($data['result'], $actor);
        }

        return new JsonResponse(['kind' => $panel->kind] + $data);
    }

    /** A real calendar day as Y-m-d, or null. */
    private function date(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }
}
