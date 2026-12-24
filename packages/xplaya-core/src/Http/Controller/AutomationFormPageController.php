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
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Automation\AutomationRule;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\AutomationAdministrator;

/**
 * GET/POST /admin/automations/new and /admin/automations/{id}/edit - one
 * screen for both. The conditions and the actions are edited as JSON, the
 * same format the Setup IA plan uses and the validator checks: a visual
 * builder can come later, and it would have to produce this very JSON.
 *
 * Whatever the administrator typed is shown again when the rule is refused,
 * together with every problem found, each with its path.
 */
#[AsController]
final class AutomationFormPageController
{
    private const EXAMPLE_ACTIONS = [
        ['type' => 'updateRecord', 'set' => [['field' => 'campo', 'value' => 'valor']]],
    ];

    public function __construct(
        private readonly AutomationAdministrator $automations,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly \Xplaya\Core\Admin\SystemSettingsAdministrator $settings,
        private readonly \Xplaya\Core\Http\Labels $labels,
    ) {
    }

    #[Route(path: '/admin/automations/new', name: 'xplaya_admin_automation_new', methods: ['GET', 'POST'], defaults: ['id' => null])]
    #[Route(path: '/admin/automations/{id}/edit', name: 'xplaya_admin_automation_edit', methods: ['GET', 'POST'])]
    #[IsGranted('xplaya.automationManage')]
    public function __invoke(Request $request, ?string $id): Response
    {
        $existing = null;
        if ($id !== null) {
            try {
                $existing = $this->automations->find($id);
            } catch (\LogicException $e) {
                throw new NotFoundHttpException($e->getMessage());
            }
        }

        if (!$request->isMethod('POST')) {
            return $this->render($existing === null ? [
                'name' => '',
                'entityName' => (string) $request->query->get('entity', ''),
                'event' => 'afterUpdate',
                'executionMode' => 'atomic',
                'schedule' => '0 8 * * *',
                'repeatPolicy' => 'once',
                'conditions' => '[]',
                'actions' => $this->pretty(self::EXAMPLE_ACTIONS),
            ] : [
                'name' => $existing['name'],
                'entityName' => $existing['entityName'],
                'event' => $existing['event'],
                'executionMode' => $existing['executionMode'],
                'schedule' => (string) ($existing['schedule'] ?? '0 8 * * *'),
                'repeatPolicy' => (string) ($existing['repeatPolicy'] ?? 'once'),
                'conditions' => $this->pretty($existing['conditions']),
                'actions' => $this->pretty($existing['actions']),
            ], [], $existing);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_automation_form', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $form = [
            'name' => (string) $request->request->get('name', ''),
            'entityName' => $existing['entityName'] ?? (string) $request->request->get('entityName', ''),
            'event' => (string) $request->request->get('event', ''),
            'executionMode' => (string) $request->request->get('executionMode', ''),
            'schedule' => trim((string) $request->request->get('schedule', '')),
            'repeatPolicy' => (string) $request->request->get('repeatPolicy', 'once'),
            'conditions' => (string) $request->request->get('conditions', ''),
            'actions' => (string) $request->request->get('actions', ''),
        ];

        // A scheduled rule has no save to wait for: it always runs after the fact.
        if ($form['event'] === 'scheduled') {
            $form['executionMode'] = 'eventual';
        }

        $issues = [];
        $conditions = $this->decode($form['conditions'], 'conditions', $issues);
        $actions = $this->decode($form['actions'], 'actions', $issues);

        if ($issues === []) {
            try {
                if ($existing === null) {
                    $this->automations->create($form['name'], $form['entityName'], $form['event'], $form['executionMode'], $conditions, $actions, schedule: $form['schedule'], repeatPolicy: $form['repeatPolicy']);
                    $request->getSession()->getFlashBag()->add('success', 'Regla creada.');
                } else {
                    $this->automations->update($existing['id'], $form['name'], $form['event'], $form['executionMode'], $conditions, $actions, $form['schedule'], $form['repeatPolicy']);
                    $request->getSession()->getFlashBag()->add('success', 'Regla guardada.');
                }

                return new RedirectResponse($this->router->generate('xplaya_admin_automations'));
            } catch (InvalidAutomationRuleException $e) {
                $issues = $e->issues;
            }
        }

        return $this->render($form, $issues, $existing, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @param array<int, string> $issues
     * @return array<mixed>
     */
    private function decode(string $json, string $field, array &$issues): array
    {
        try {
            $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $issues[] = sprintf('%s: no es un JSON válido (%s).', $field, $e->getMessage());

            return [];
        }

        if (!is_array($value)) {
            $issues[] = sprintf('%s: debe ser una lista.', $field);

            return [];
        }

        return $value;
    }

    /** @param array<mixed> $value */
    private function pretty(array $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * The rules before and after this one, in the order the list shows them.
     *
     * @param array<string, mixed>|null $existing
     * @return array{previous: ?string, next: ?string}
     */
    private function neighbours(?array $existing): array
    {
        $ids = [];
        if ($existing !== null) {
            foreach (\Xplaya\Core\Http\AutomationDiagram::groups($this->automations->all()) as $group) {
                $ids = [...$ids, ...array_column($group['rules'], 'id')];
            }
        }
        $at = array_search($existing['id'] ?? null, $ids, true);

        return [
            'previous' => $at === false ? null : ($ids[$at - 1] ?? null),
            'next' => $at === false ? null : ($ids[$at + 1] ?? null),
        ];
    }

    /**
     * @param array<string, string> $form
     * @param array<int, string> $issues
     * @param array<string, mixed>|null $existing
     */
    private function render(array $form, array $issues, ?array $existing, int $status = Response::HTTP_OK): Response
    {
        $entityNames = array_keys($this->entities->all());
        sort($entityNames, SORT_NATURAL | SORT_FLAG_CASE);

        return new Response($this->twig->render('@XplayaCore/admin/automations/form.html.twig', [
            'form' => $form,
            'zoneName' => $this->settings->timeZone(),
            'nextRunLocal' => $this->settings->localMoment($existing['nextRunAt'] ?? null),
            'lastRunLocal' => $this->settings->localMoment($existing['lastRunAt'] ?? null),
            'issues' => $issues,
            'existing' => $existing,
            'entityNames' => $entityNames,
            'events' => AutomationRule::EVENTS,
            'neighbours' => $this->neighbours($existing),
            'palette' => \Xplaya\Core\Http\AutomationFieldPalette::build($this->entities->all(), $this->labels),
        ]), $status);
    }
}
