<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Http\LocaleContext;

/**
 * Cambia el idioma activo de la sesion (docs/27) y vuelve a la pagina de
 * origen - mismo espiritu que el toggle de tema claro/oscuro
 * (backend/assets/app.js), pero del lado del servidor porque las
 * etiquetas se resuelven al renderizar Twig, no en el navegador. Un
 * locale que no esta en LocaleContext::availableLocales() se ignora en
 * silencio en vez de fallar - un link armado a mano con un valor viejo no
 * debe romper la navegacion, solo no tener efecto.
 */
#[AsController]
final class LocaleSwitchController
{
    public function __construct(
        private readonly LocaleContext $localeContext,
    ) {
    }

    #[Route(path: '/locale/{locale}', name: 'xplaya_locale_switch', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $locale, Request $request): Response
    {
        $this->localeContext->set($locale);

        $referer = $request->headers->get('Referer');

        return new RedirectResponse($referer !== null && $referer !== '' ? $referer : '/');
    }
}
