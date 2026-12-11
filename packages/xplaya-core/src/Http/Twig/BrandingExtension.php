<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Twig;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Xplaya\Core\Admin\BrandingAdministrator;

/** `brand_url('logo' | 'logo-oscuro' | 'favicon')` - address of the image in use, with its version. */
final class BrandingExtension extends AbstractExtension
{
    public function __construct(
        private readonly BrandingAdministrator $branding,
        private readonly UrlGeneratorInterface $router,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('brand_url', $this->url(...)),
            new TwigFunction('brand_is_custom', $this->branding->isCustom(...)),
        ];
    }

    public function url(string $kind): string
    {
        return $this->router->generate('xplaya_branding_asset', ['kind' => $kind, 'v' => $this->branding->version($kind)]);
    }
}
