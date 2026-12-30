<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Dashboard\Dashboard;
use Xplaya\Core\Access\Dashboard\DashboardLayout;
use Xplaya\Core\Access\Dashboard\DashboardPeriod;
use Xplaya\Core\Access\Dashboard\PanelKindRegistry;
use Xplaya\Core\Admin\AiSetup;
use Xplaya\Core\Admin\DashboardAdministrator;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Security\Human\XplayaUser;
use Xplaya\Core\Security\UserContextFactory;

/**
 * The home page behind login. A person sees one tab per dashboard assigned to
 * one of their roles (administrators see all of them), the first one unless
 * `?tablero=` names another, limited to the period in `?periodo=`. Only the
 * panels of the open tab are drawn, and each one asks for its own data, so a
 * slow report never holds the page. With no dashboard to show, the page keeps
 * its shortcuts to the main lists.
 */
#[AsController]
final class DashboardController
{
    public function __construct(
        private readonly Environment $twig,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly DashboardAdministrator $dashboards,
        private readonly PanelKindRegistry $kinds,
        private readonly UserContextFactory $userContexts,
        private readonly UrlGeneratorInterface $router,
        private readonly EntityMetaProviderInterface $entities,
        private readonly AiSetup $aiSetup,
    ) {
    }

    #[Route(path: '/', name: 'xplaya_dashboard', methods: ['GET'], defaults: ['_help_context' => 'Dashboard.home'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(?Request $request = null): Response
    {
        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        $actor = $this->userContexts->fromToken($token);

        if (in_array('ROLE_ADMIN', $user?->getRoles() ?? [], true) && $this->aiSetup->awaitsWelcome()) {
            return new RedirectResponse($this->router->generate('xplaya_admin_ai_onboarding'));
        }

        $visible = array_values(array_filter($this->dashboards->all(), static fn (Dashboard $d): bool => $d->isVisibleTo($actor)));

        $current = $visible[0] ?? null;
        $wanted = (string) $request?->query->get('tablero', '');
        foreach ($visible as $dashboard) {
            if ($dashboard->id === $wanted) {
                $current = $dashboard;
            }
        }

        $period = DashboardPeriod::fromInput($request?->query->get('periodo'));
        [$from, $to] = $period->range(new \DateTimeImmutable('today'));

        $panels = [];
        foreach (DashboardLayout::resolve($current !== null ? $this->dashboards->panels($current->id) : []) as $placed) {
            $panel = $placed['panel'];
            if (!$this->kinds->has($panel->kind)) {
                continue;
            }

            $panels[] = [
                'x' => $placed['x'],
                'y' => $placed['y'],
                'width' => $panel->width,
                'height' => $panel->height,
                'template' => $this->kinds->get($panel->kind)->template(),
                'url' => $this->router->generate('xplaya_panel_data', ['id' => $panel->id] + array_filter(['from' => $from, 'to' => $to])),
            ];
        }

        return new Response($this->twig->render('@XplayaCore/dashboard/index.html.twig', [
            'name' => $user instanceof XplayaUser ? $user->getName() : null,
            'tabs' => $visible,
            'current' => $current,
            'panels' => $panels,
            'period' => $period,
            'periods' => DashboardPeriod::cases(),
            // Only the lists that exist in this installation get a shortcut.
            'shortcuts' => array_values(array_filter(['Account', 'Contact', 'Task'], $this->entities->has(...))),
        ]));
    }
}
