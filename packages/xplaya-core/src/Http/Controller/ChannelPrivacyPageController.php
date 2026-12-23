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
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\ChannelPrivacyAdministrator;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET/POST /admin/channels/privacy - anonymize or delete a person's data.
 * The search goes by POST so that it never stays in an address. Administrators only.
 */
#[AsController]
final class ChannelPrivacyPageController
{
    public function __construct(
        private readonly ChannelPrivacyAdministrator $privacy,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/admin/channels/privacy', name: 'xplaya_admin_channel_privacy', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        $term = '';
        $results = null;

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_channel_privacy', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }
            $admin = $this->userContexts->fromToken($this->tokenStorage->getToken());
            $do = (string) $request->request->get('do');
            if ($do === 'search') {
                $term = trim((string) $request->request->get('term', ''));
                $results = $this->privacy->search($term, $admin);
            } else {
                $record = (string) $request->request->get('record', '');
                $delete = str_starts_with($do, 'delete');
                $problem = $record !== ''
                    ? $this->privacy->erasePerson($record, $delete, $admin)
                    : $this->privacy->eraseConversation((string) $request->request->get('conversation', ''), $delete, $admin);
                $request->getSession()->getFlashBag()->add(
                    $problem === null ? 'success' : 'warning',
                    $problem ?? ($delete ? 'Se borraron los datos de la persona.' : 'Se anonimizaron los datos de la persona.'),
                );

                return new RedirectResponse($this->router->generate('xplaya_admin_channel_privacy'));
            }
        }

        $destination = $this->privacy->destination();

        return new Response($this->twig->render('@XplayaCore/admin/channels/privacy.html.twig', [
            'term' => $term,
            'results' => $results,
            'destination' => $destination,
            'conversations' => $this->privacy->conversations(),
            'retention' => ChannelPrivacyAdministrator::RETENTION_DAYS,
        ]));
    }
}
