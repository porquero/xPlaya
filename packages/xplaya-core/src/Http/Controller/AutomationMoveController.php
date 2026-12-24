<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\AutomationAdministrator;
use Xplaya\Core\Http\AutomationDiagram;

/**
 * POST /admin/automations/{id}/move - changes the execution order of a rule
 * from the rule list (view=list) or from the diagram view of a rule
 * ("from"), and goes back there.
 */
#[AsController]
final class AutomationMoveController
{
    public function __construct(
        private readonly AutomationAdministrator $automations,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/automations/{id}/move', name: 'xplaya_admin_automation_move', methods: ['POST'])]
    #[IsGranted('xplaya.automationManage')]
    public function __invoke(Request $request, string $id): RedirectResponse
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_automation_move', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $rule = $this->automations->find($id);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        $back = $this->router->generate('xplaya_admin_automations');
        if ($request->request->get('view') === 'list') {
            $found = [];
            foreach (AutomationDiagram::groups($this->automations->all()) as $group) {
                if (in_array($id, array_column($group['rules'], 'id'), true)) {
                    $found = $group['rules'];
                }
            }
        } else {
            $moment = (string) $request->request->get('moment', '');
            $found = AutomationDiagram::inOrder($this->automations->all(), $rule['entityName'], $moment);
            $back = $this->router->generate('xplaya_admin_automation_diagram', [
                'id' => (string) $request->request->get('from', $id),
                'momento' => $moment,
            ]);
        }

        // Rules of the other mode never swap with this one: it would not change what runs first.
        $together = array_column(array_filter($found, static fn (array $other): bool => $other['executionMode'] === $rule['executionMode']), 'id');
        $this->automations->move($id, $request->request->get('direction') === 'up' ? -1 : 1, $together);

        return new RedirectResponse($back);
}
}
