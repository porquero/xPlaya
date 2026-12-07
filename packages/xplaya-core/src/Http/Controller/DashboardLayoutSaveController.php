<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Dashboard\InvalidReportingConfigException;
use Xplaya\Core\Admin\DashboardAdministrator;

/**
 * POST /admin/dashboards/{id}/layout (JSON) - saves where each panel sits and
 * how big it is: `{ "cells": [{ "id", "x", "y", "w", "h", "drillDown" }] }`.
 */
#[AsController]
final class DashboardLayoutSaveController
{
    public function __construct(
        private readonly DashboardAdministrator $dashboards,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/dashboards/{id}/layout', name: 'xplaya_admin_dashboard_layout_save', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $id, Request $request): Response
    {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_dashboard_layout', (string) ($payload['_csrf_token'] ?? '')))) {
            return new JsonResponse(['error' => 'La solicitud no es válida; recarga la página e inténtalo de nuevo.'], Response::HTTP_BAD_REQUEST);
        }

        $cells = [];
        foreach ((array) ($payload['cells'] ?? []) as $cell) {
            $cell = (array) $cell;
            $cells[] = [
                'id' => (string) ($cell['id'] ?? ''),
                'x' => (int) ($cell['x'] ?? 0),
                'y' => (int) ($cell['y'] ?? 0),
                'w' => (int) ($cell['w'] ?? 0),
                'h' => (int) ($cell['h'] ?? 0),
                'drillDown' => array_key_exists('drillDown', $cell) ? (bool) $cell['drillDown'] : null,
            ];
        }

        try {
            $this->dashboards->saveLayout($id, $cells);
        } catch (InvalidReportingConfigException $e) {
            return new JsonResponse(['error' => implode(' ', $e->issues)], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\LogicException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['ok' => true]);
    }
}
