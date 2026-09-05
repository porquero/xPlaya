<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Http\EntityFormFields;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET/POST /entities/{type}/{id}/edit - the human-facing twin of
 * UpdateEntityController (docs/12 section 4). No path collision with
 * EntityDetailPageController here (unlike the /new route): "edit" is a
 * third path segment, so it never matches /entities/{type}/{id} at all
 * regardless of route registration order.
 *
 * The GET form is seeded from DataAccess::find(), which already applies
 * this actor's row-scoped field mask - a field they cannot read never
 * makes it into the form at all, the same as it never makes it into the
 * JSON payload. A field they CAN read but not edit does still show an
 * input; DataAccess::update() rejects it on submit (FieldNotAllowedException,
 * caught below like every other AccessException) - see EntityFormFields'
 * docblock for why that trade-off is deliberate.
 */
#[AsController]
final class EntityEditPageController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
        private readonly EntityFormFields $formFields,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/edit', name: 'xplaya_entity_edit', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, string $id, Request $request): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $currentRow = $this->dataAccess->find($type, $id, $actor);
        if ($currentRow === null) {
            throw new NotFoundHttpException(sprintf('%s#%s not found.', $type, $id));
        }

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_edit', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }

            $changes = $this->payloadFromForm($request, $meta);

            try {
                $this->dataAccess->update($type, $id, $changes, $actor);

                return new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));
            } catch (AccessException $e) {
                return new Response($this->twig->render('@XplayaCore/entity/edit.html.twig', [
                    'type' => $type,
                    'id' => $id,
                    'fields' => $this->formFields->build($meta, [...$currentRow, ...$changes], $this->assignableUsers($meta, $actor)),
                    'error' => $e->getMessage(),
                ]));
            }
        }

        return new Response($this->twig->render('@XplayaCore/entity/edit.html.twig', [
            'type' => $type,
            'id' => $id,
            'fields' => $this->formFields->build($meta, $currentRow, $this->assignableUsers($meta, $actor)),
            'error' => null,
        ]));
    }

    /** @return array<string, mixed> */
    private function payloadFromForm(Request $request, EntityMeta $meta): array
    {
        $data = [];

        foreach ($meta->layout->detailFields as $logicalName) {
            $field = $meta->fieldByLogicalName($logicalName);
            if ($field === null || $field->visibility !== FieldVisibility::Standard) {
                continue;
            }

            if ($field->type === FieldType::Bool) {
                $data[$logicalName] = $request->request->has($logicalName);
                continue;
            }

            if (!$request->request->has($logicalName)) {
                // Absent on an edit means "leave unchanged" - the field
                // simply is not part of $changes, matching
                // DataAccess::update()'s own treatment of an absent key
                // (most visibly for 'teams', but the same reasoning
                // applies to any field the form did not submit).
                continue;
            }

            $raw = (string) $request->request->get($logicalName);
            $data[$logicalName] = match ($field->type) {
                FieldType::Int => $raw === '' ? null : (int) $raw,
                default => $raw === '' ? null : $raw,
            };
        }

        return $data;
    }

    /** @return array<int, array{id: string, name: string}> */
    private function assignableUsers(EntityMeta $meta, UserContext $actor): array
    {
        if ($meta->fieldByLogicalName('assignedUserId') === null || !$this->entities->has('User')) {
            return [];
        }

        try {
            $result = $this->dataAccess->list('User', new QueryCriteria(limit: 200, orderBy: ['name' => 'asc']), $actor);
        } catch (AccessException) {
            return [];
        }

        return array_map(
            static fn (array $row): array => ['id' => (string) $row['id'], 'name' => (string) ($row['name'] ?? $row['id'])],
            $result->rows,
        );
    }
}
