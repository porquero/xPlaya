<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\AutomationAdministrator;
use Xplaya\Core\Http\AutomationDiagram;

/**
 * POST /admin/automations/reorder - saves the order the rules of one group of
 * the list were dragged into (ids[]).
 */
#[AsController]
final class AutomationReorderController
{
    public function __construct(
        private readonly AutomationAdministrator $automations,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/automations/reorder', name: 'xplaya_admin_automation_reorder', methods: ['POST'])]
    #[IsGranted('xplaya.automationManage')]
    public function __invoke(Request $request): RedirectResponse
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_automation_reorder', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $ids = array_values(array_filter($request->request->all('ids'), 'is_string'));
        foreach (AutomationDiagram::groups($this->automations->all()) as $group) {
            $members = array_column($group['rules'], 'id');
            // Only a whole group, as the list shows it now: a rule added or
            // removed meanwhile makes the dragged order stale.
            if (count($ids) === count($members) && array_diff($members, $ids) === []) {
                $this->automations->reorder($ids);
                $request->getSession()->getFlashBag()->add('success', 'Orden aplicado.');

                return new RedirectResponse($this->router->generate('xplaya_admin_automations'));
            }
        }
        $request->getSession()->getFlashBag()->add('danger', 'Las reglas cambiaron mientras ordenabas. Vuelve a intentarlo.');

        return new RedirectResponse($this->router->generate('xplaya_admin_automations'));
    }
}
