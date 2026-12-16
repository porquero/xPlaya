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
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Selection\SelectionGroup;
use Xplaya\Core\Access\Selection\SelectionOperator;
use Xplaya\Core\Access\Selection\SelectionRule;
use Xplaya\Core\Admin\SelectionRuleAdministrator;
use Xplaya\Core\Http\Labels;

/**
 * GET/POST /admin/schema/entities/{entity}/layout/selection-rules - the
 * rules that say which records of this entity may be chosen when linking
 * them from another record (for example, only products active for sale).
 * One screen: the list of rules, and the editor of one rule (?rule=id or
 * ?rule=new). The condition tree travels as one JSON field built by the
 * editor script; the administrator validates it before anything is saved.
 */
#[AsController]
final class SchemaEntitySelectionRulesPageController
{
    public function __construct(
        private readonly SelectionRuleAdministrator $rules,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly Labels $labels,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout/selection-rules', name: 'xplaya_admin_schema_entity_selection_rules', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_selection_rules', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }

            $id = (string) $request->request->get('id', '');
            try {
                if ($request->request->get('action') === 'delete') {
                    $this->rules->delete($id);
                } else {
                    $decoded = json_decode((string) $request->request->get('conditions', ''), true);
                    $this->rules->save(
                        $id === '' ? null : $id,
                        $entity,
                        (string) $request->request->get('name', ''),
                        SelectionGroup::fromArray(is_array($decoded) ? $decoded : []),
                        $request->request->getBoolean('enforce'),
                        $request->request->getBoolean('isDefault'),
                    );
                }

                return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_selection_rules', ['entity' => $entity]));
            } catch (\InvalidArgumentException | \LogicException $e) {
                return $this->render($entity, $id === '' ? 'new' : $id, $e->getMessage(), $request);
            }
        }

        return $this->render($entity, (string) $request->query->get('rule', ''), null, $request);
    }

    private function render(string $entity, string $ruleParam, ?string $error, Request $request): Response
    {
        $meta = $this->entities->get($entity);
        $editing = null;
        if ($ruleParam !== '' && $ruleParam !== 'new') {
            $editing = $this->rules->find($ruleParam);
            if ($editing === null || $editing->entityName !== $entity) {
                throw new NotFoundHttpException('Unknown rule.');
            }
        }

        // On a rejected save, show what was typed, not the stored rule.
        $draft = null;
        if ($error !== null && $request->isMethod('POST') && $request->request->get('action') !== 'delete') {
            $decoded = json_decode((string) $request->request->get('conditions', ''), true);
            $draft = [
                'name' => (string) $request->request->get('name', ''),
                'conditions' => SelectionGroup::fromArray(is_array($decoded) ? $decoded : [])->toArray(),
                'enforce' => $request->request->getBoolean('enforce'),
                'isDefault' => $request->request->getBoolean('isDefault'),
            ];
        } elseif ($editing instanceof SelectionRule) {
            $draft = [
                'name' => $editing->name,
                'conditions' => $editing->conditions->toArray(),
                'enforce' => $editing->enforce,
                'isDefault' => $editing->isDefault,
            ];
        } elseif ($ruleParam === 'new') {
            $draft = ['name' => '', 'conditions' => ['op' => 'and', 'items' => []], 'enforce' => true, 'isDefault' => $this->rules->rulesFor($entity) === []];
        }

        $fields = [];
        foreach ($this->rules->comparableFields($entity) as $name => $type) {
            $definition = $meta->fieldByLogicalName($name);
            $options = [];
            foreach ($definition?->enumOptions ?? [] as $option) {
                $options[] = ['value' => $option->value, 'label' => $option->label];
            }
            $fields[] = [
                'name' => $name,
                'label' => $this->labels->field($entity, $name),
                'type' => $type->value,
                'operators' => array_map(static fn (SelectionOperator $op): string => $op->value, SelectionOperator::allowedFor($type)),
                'options' => $options,
                'isBool' => $type === FieldType::Bool,
            ];
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_selection_rules.html.twig', [
            'meta' => $meta,
            'rules' => $this->rules->rulesFor($entity),
            'ruleId' => $editing?->id,
            'draft' => $draft,
            'fields' => $fields,
            'error' => $error,
        ]), $error !== null ? 422 : 200);
    }
}
