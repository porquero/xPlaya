<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Exception\StorageUnavailableException;
use Xplaya\Core\Admin\BrandingAdministrator;

/**
 * POST /admin/settings/branding - uploads or restores one of the brand images.
 * Its own form (multipart), so saving it never touches the other settings.
 */
#[AsController]
final class BrandingSaveController
{
    public function __construct(
        private readonly BrandingAdministrator $branding,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/settings/branding', name: 'xplaya_admin_settings_branding', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_settings_branding', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $flashes = $request->getSession()->getFlashBag();
        $changed = 0;

        foreach (array_keys(BrandingAdministrator::KINDS) as $kind) {
            try {
                if ($request->request->getBoolean('reset_' . $kind)) {
                    $this->branding->reset($kind);
                    ++$changed;
                }
                $file = $request->files->get('file_' . $kind);
                if ($file instanceof UploadedFile) {
                    if (!$file->isValid()) {
                        throw new \InvalidArgumentException('No se recibió el archivo (puede superar el máximo del servidor).');
                    }
                    $this->branding->upload($kind, $file->getClientOriginalName(), $file->getPathname());
                    ++$changed;
                }
            } catch (\InvalidArgumentException|StorageUnavailableException $e) {
                $flashes->add('error', $e->getMessage());
            }
        }

        if ($changed > 0) {
            $flashes->add('success', 'Imagen guardada. Si no ves el cambio, recarga la página.');
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_settings'));
    }
}
