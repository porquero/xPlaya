<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\AiSetup;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Http\AiCatalog;

/**
 * GET/POST /admin/conectar-ia - the first steps after installing: choose the
 * provider and the model and paste the key. It saves the same three settings
 * as the AI card of /admin/settings; leaving it changes nothing.
 */
#[AsController]
final class AiOnboardingPageController
{
    public function __construct(
        private readonly AiSetup $setup,
        private readonly SystemSettingsAdministrator $settings,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route(path: '/admin/conectar-ia', name: 'xplaya_admin_ai_onboarding', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        $this->setup->welcomeShown();

        $provider = (string) $request->request->get('provider', $this->settings->provider() ?? 'claude');
        $provider = isset(AiCatalog::PROVIDERS[$provider]) ? $provider : 'claude';
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->csrf->isTokenValid(new CsrfToken('xplaya_ai_onboarding', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }
            $model = (string) AiCatalog::model($request, $provider);
            $key = trim((string) $request->request->get('apiKey', ''));
            try {
                if ($key === '') {
                    throw new \InvalidArgumentException('Pega la clave que generaste.');
                }
                $this->settings->setAiSettings($provider, $model, $key);
                $request->getSession()->getFlashBag()->add('success', 'La inteligencia artificial quedó conectada. Revisa la instrucción y genera tu plan cuando quieras.');

                return new RedirectResponse($this->router->generate('xplaya_admin_setup_ia'));
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/ai_onboarding/index.html.twig', [
            'providers' => AiCatalog::PROVIDERS,
            'provider' => $provider,
            'error' => $error,
        ]));
    }
}
