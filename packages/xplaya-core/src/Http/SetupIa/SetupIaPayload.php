<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\SetupIa;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;

/**
 * Lee el cuerpo JSON de las solicitudes de la pantalla Setup IA y verifica
 * su token CSRF (viaja dentro del JSON, igual que en
 * SchemaEntityLayoutDetailSaveController). Una sola copia para los cinco
 * controladores JSON de la pantalla.
 */
final class SetupIaPayload
{
    public const CSRF_ID = 'xplaya_admin_setup_ia';

    public function __construct(private readonly CsrfTokenManagerInterface $csrfTokenManager)
    {
    }

    /** @return array<string, mixed> */
    public function read(Request $request): array
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            throw new BadRequestHttpException('Payload inválido.');
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_ID, (string) ($data['_csrf_token'] ?? '')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public function instructionText(array $data): string
    {
        return is_string($data['instruction'] ?? null) ? $data['instruction'] : '';
    }

    /** @param array<string, mixed> $data */
    public function planText(array $data): string
    {
        return is_string($data['plan'] ?? null) ? $data['plan'] : '';
    }
}
