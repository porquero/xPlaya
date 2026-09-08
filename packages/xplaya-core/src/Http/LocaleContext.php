<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * El idioma activo para esta request (docs/27): un valor de sesion, igual
 * de simple que el toggle de tema claro/oscuro (backend/assets/app.js) pero
 * del lado del servidor, porque las etiquetas se resuelven al renderizar
 * Twig, no en el navegador. `xplaya_core.default_locale` y
 * `xplaya_core.available_locales` son de instancia (config/packages/
 * xplaya_core.yaml) - LabelResolverInterface no los conoce, se los pasa
 * quien lo llama (ver su docblock).
 */
final class LocaleContext
{
    private const SESSION_KEY = 'xplaya_locale';

    /** @param array<int, string> $availableLocales */
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly string $defaultLocale,
        private readonly array $availableLocales,
    ) {
    }

    public function defaultLocale(): string
    {
        return $this->defaultLocale;
    }

    /** @return array<int, string> */
    public function availableLocales(): array
    {
        return $this->availableLocales;
    }

    /**
     * El valor de sesion si es uno de los disponibles, si no el default de
     * la instancia - nunca un locale que el catalogo no reconoce (por
     * ejemplo, tras achicar available_locales en config).
     */
    public function current(): string
    {
        try {
            $locale = $this->requestStack->getSession()->get(self::SESSION_KEY);
        } catch (SessionNotFoundException) {
            // Sin request (consola) o sin sesion iniciada todavia (docs/13:
            // la sesion existe recien con el firewall `main`) - el default
            // de la instancia es la unica respuesta razonable.
            return $this->defaultLocale;
        }

        return is_string($locale) && in_array($locale, $this->availableLocales, true)
            ? $locale
            : $this->defaultLocale;
    }

    public function set(string $locale): void
    {
        if (!in_array($locale, $this->availableLocales, true)) {
            return;
        }

        try {
            $this->requestStack->getSession()->set(self::SESSION_KEY, $locale);
        } catch (SessionNotFoundException) {
            // No-op fuera de una request con sesion - ver current().
        }
    }
}
