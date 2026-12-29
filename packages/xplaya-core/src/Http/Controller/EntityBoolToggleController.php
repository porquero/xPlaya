<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/{id}/toggle - turns a yes/no icon field on or off from
 * the list or the detail. It is DataAccess::update() with a single key, so
 * permissions, locked records and automations apply as in the edit form. It
 * answers with an error when what ended up stored is not what was asked.
 */
#[AsController]
final class EntityBoolToggleController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly Labels $labels,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/toggle', name: 'xplaya_entity_bool_toggle', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, Request $request): JsonResponse
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_bool_toggle', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $field = (string) $request->request->get('field', '');
        $definition = $this->entities->has($type) ? $this->entities->get($type)->fieldByLogicalName($field) : null;
        if ($definition?->type !== FieldType::Bool || $definition->boolIcon === null) {
            throw new NotFoundHttpException('Unknown field.');
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $failed = $this->labels->resolve('Ui.noSePudoCambiar', 'No se pudo cambiar el valor.');

        try {
            if (!in_array($field, $this->dataAccess->editableFieldNames($type, $id, $actor), true)) {
                return new JsonResponse(['error' => $failed], 403);
            }

            $wanted = $request->request->get('value') === '1';
            $this->dataAccess->update($type, $id, [$field => $wanted], $actor);
            $row = $this->dataAccess->find($type, $id, $actor);
        } catch (AccessException|\InvalidArgumentException|\LogicException) {
            return new JsonResponse(['error' => $failed], 422);
        }

        // A formula or a rule of the entity may set the value back: say so
        // instead of leaving a click that seems to do nothing.
        $stored = (bool) ($row[$field] ?? false);

        return $stored === $wanted
            ? new JsonResponse(['value' => $stored])
            : new JsonResponse(['error' => $failed], 422);
    }
}
