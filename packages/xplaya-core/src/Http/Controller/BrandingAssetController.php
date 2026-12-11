<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Xplaya\Core\Admin\BrandingAdministrator;

/**
 * GET /branding/{kind} - the logo or favicon in use. Public on purpose: the
 * login screen and the browser tab need it before anyone signs in. An SVG is
 * served with a policy that stops any script inside it from running.
 */
#[AsController]
final class BrandingAssetController
{
    public function __construct(private readonly BrandingAdministrator $branding)
    {
    }

    #[Route(path: '/branding/{kind}', name: 'xplaya_branding_asset', methods: ['GET'], requirements: ['kind' => 'logo|logo-oscuro|favicon'])]
    public function __invoke(string $kind): Response
    {
        if (!isset(BrandingAdministrator::KINDS[$kind])) {
            throw new NotFoundHttpException();
        }

        $asset = $this->branding->read($kind);
        $stream = $asset['stream'];

        $response = new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        });
        $response->headers->set('Content-Type', $asset['mime']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        // The address carries a version token, so a changed image gets a new URL.
        $response->headers->set('Cache-Control', 'public, max-age=86400');

        return $response;
    }
}
