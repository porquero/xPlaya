<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/{id}/answer - un botón de acción del detalle.
 *
 * Guarda la acción elegida en el campo de respuesta del campo de botones
 * indicado, con el mismo DataAccess::update() de cualquier edición: los
 * permisos de la persona, las reglas automáticas y la validación de que sea
 * una acción ofrecida y de que no se responda dos veces valen igual que
 * para un guardado normal. Este controlador no decide nada de eso.
 *
 * A quien pide JSON (el botón de una fila, sin recargar) se le devuelve el
 * estado en que quedó el registro en vez de redirigirlo al detalle.
 */
#[AsController]
final class EntityActionAnswerController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/answer', name: 'xplaya_entity_answer', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, Request $request): RedirectResponse|JsonResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_answer', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $back = new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));

        $palette = $this->entities->get($type)->fieldByLogicalName((string) $request->request->get('field'));
        if ($palette === null || !$palette->matrixActions) {
            throw new NotFoundHttpException('Ese campo no es de botones de acción.');
        }

        return $this->answerMatrix($type, $id, $palette->logicalName, trim((string) $request->request->get('value')), $request, $back);
    }

    private function answerMatrix(string $type, string $id, string $field, string $code, Request $request, RedirectResponse $back): RedirectResponse|JsonResponse
    {
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $wantsJson = in_array('application/json', $request->getAcceptableContentTypes(), true);

        try {
            $record = $this->dataAccess->find($type, $id, $actor);
            $rows = \Xplaya\Core\Access\MatrixValue::withSelected(\Xplaya\Core\Access\MatrixValue::decode($record[$field] ?? null), $code);
            if ($rows === null) {
                throw new NotFoundHttpException('Esa acción no se ofrece en este registro.');
            }
            // Who may answer is checked inside, button by button.
            $this->dataAccess->answerAction($type, $id, [$field => $rows], $actor);
        } catch (AccessException $e) {
            if ($wantsJson) {
                return new JsonResponse(['error' => $e->getMessage()], 422);
            }
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());

            return $back;
        }

        if ($wantsJson) {
            return new JsonResponse(['value' => true, 'status' => $this->statusOf($type, $id, $actor)]);
        }

        $request->getSession()->getFlashBag()->add('success', 'Respuesta registrada.');

        return $back;
    }

    /** @return ?array{label: string, color: ?string} */
    private function statusOf(string $type, string $id, \Xplaya\Core\Access\UserContext $actor): ?array
    {
        try {
            $value = (string) ($this->dataAccess->find($type, $id, $actor)['status'] ?? '');
        } catch (AccessException) {
            return null;
        }

        foreach ($this->entities->get($type)->fieldByLogicalName('status')?->enumOptions ?? [] as $option) {
            if ($option->value === $value) {
                return ['label' => $option->label, 'color' => $option->color];
            }
        }

        return null;
    }
}
