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
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SelectionRuleAdministrator;

/**
 * GET/POST /admin/schema/entities/{entity}/layout/selection-relations - for
 * each relation of this entity where a record of another entity is chosen,
 * which selection rule applies: the default rule of the target entity
 * (inherit), none, or a specific one. One Save for all relations at once.
 */
#[AsController]
final class SchemaEntitySelectionRelationsPageController
{
    public function __construct(
        private readonly SelectionRuleAdministrator $rules,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout/selection-relations', name: 'xplaya_admin_schema_entity_selection_relations', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $eligible = $this->rules->eligibleRelations($entity);

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_selection_relations', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }

            $posted = $request->request->all('choice');
            $choices = [];
            foreach ($eligible as $name => $relation) {
                $raw = (string) ($posted[$name] ?? 'inherit');
                if ($raw === 'inherit' || $raw === 'none') {
                    $choices[$name] = ['mode' => $raw, 'ruleId' => null];
                } else {
                    $choices[$name] = ['mode' => 'rule', 'ruleId' => $raw];
                }
            }

            try {
                $this->rules->saveChoices($entity, $choices);

                return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
            } catch (\InvalidArgumentException | \LogicException $e) {
                return $this->render($entity, $eligible, $e->getMessage());
            }
        }

        return $this->render($entity, $eligible, null);
    }

    /** @param array<string, \Xplaya\Core\Access\Meta\RelationDefinition> $eligible */
    private function render(string $entity, array $eligible, ?string $error): Response
    {
        $saved = $this->rules->choicesFor($entity);
        $rows = [];
        foreach ($eligible as $name => $relation) {
            $options = $this->rules->rulesFor($relation->targetEntity);
            $default = null;
            foreach ($options as $rule) {
                if ($rule->isDefault) {
                    $default = $rule->name;
                }
            }
            $choice = $saved[$name] ?? ['mode' => 'inherit', 'ruleId' => null];
            $rows[] = [
                'name' => $name,
                'targetEntity' => $relation->targetEntity,
                'rules' => $options,
                'defaultName' => $default,
                'selected' => $choice['mode'] === 'rule' ? (string) $choice['ruleId'] : $choice['mode'],
            ];
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_selection_relations.html.twig', [
            'meta' => $this->entities->get($entity),
            'relations' => $rows,
            'error' => $error,
        ]), $error !== null ? 422 : 200);
    }
}
