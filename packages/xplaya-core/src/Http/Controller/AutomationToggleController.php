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
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Core\Admin\AutomationAdministrator;

/**
 * POST /admin/automations/{id}/toggle - switches a rule on or off. Switching
 * on validates it again against the schema as it is now: a rule that used a
 * field deleted since is refused, with the reason, and stays off.
 */
#[AsController]
final class AutomationToggleController
{
    public function __construct(
        private readonly AutomationAdministrator $automations,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/automations/{id}/toggle', name: 'xplaya_admin_automation_toggle', methods: ['POST'])]
    #[IsGranted('xplaya.automationManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_automation_toggle', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $turnOn = !$this->automations->find($id)['isActive'];
            $this->automations->setActive($id, $turnOn);
            $request->getSession()->getFlashBag()->add('success', $turnOn ? 'Regla activada.' : 'Regla desactivada.');
        } catch (InvalidAutomationRuleException $e) {
            $request->getSession()->getFlashBag()->add('error', 'No se puede activar: ' . implode(' ', $e->issues));
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_automations'));
    }
}
