<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\LocaleContext;
use Xplaya\Core\Http\NumberFields;

/**
 * Expone Http\Labels a las plantillas: `{{ label('Account') }}`,
 * `{{ label('Account.plural', 'Cuentas') }}`, `{{ label('Account.' ~
 * field) }}`. Primer Twig\Extension del motor.
 *
 * `current_locale()`/`available_locales()` exponen LocaleContext para el
 * selector de idioma de _app_layout.html.twig - no hace falta pasarlos a
 * mano desde cada controlador, igual que csrf_token()/is_granted() ya son
 * globales en toda plantilla.
 */
final class LabelExtension extends AbstractExtension
{
    public function __construct(
        private readonly Labels $labels,
        private readonly LocaleContext $localeContext,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('amount', static fn (mixed $value, bool|string $withSymbol = false): string => NumberFields::format($value, $withSymbol)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('label', fn (string $key, ?string $default = null): string => $this->labels->resolve($key, $default)),
            new TwigFunction('current_locale', fn (): string => $this->localeContext->current()),
            new TwigFunction('available_locales', fn (): array => $this->localeContext->availableLocales()),
        ];
    }
}
