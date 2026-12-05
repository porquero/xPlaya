<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Automation\RuleResult;
use Xplaya\Core\Access\Contract\AutomationEngineInterface;

/** POST /admin/automations/runs/{id}/retry - resumes a failed eventual run from the step that failed. */
#[AsController]
final class AutomationRetryController
{
    public function __construct(
        private readonly AutomationEngineInterface $engine,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/automations/runs/{id}/retry', name: 'xplaya_admin_automation_retry', methods: ['POST'])]
    #[IsGranted('xplaya.automationManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_automation_retry', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $flashes = $request->getSession()->getFlashBag();

        try {
            $result = $this->engine->retry($id);
            if ($result->status === RuleResult::DONE) {
                $flashes->add('success', 'La ejecución se completó.');
            } else {
                $flashes->add('error', sprintf('La ejecución volvió a fallar en el paso %d: %s', $result->step, (string) $result->error));
            }
        } catch (\InvalidArgumentException $e) {
            $flashes->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_automation_runs'));
    }
}
