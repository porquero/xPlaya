<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Channel\LeadConfig;
use Xplaya\Core\Access\Channel\LeadFields;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\LeadConfigAdministrator;
use Xplaya\Core\Admin\LeadSetup;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET/POST /admin/channels/leads - where the lead ad forms are saved, and a
 * button to try it without depending on Meta. Administrators only.
 */
#[AsController]
final class ChannelLeadsPageController
{
    private const BLANK_QUESTIONS = 3;

    private const SAMPLE = "full_name: Camila Soto\nphone_number: 9 1234 5678\nemail: camila.soto@example.com\n¿Qué necesitas?: Una cotización";

    public function __construct(
        private readonly LeadConfigAdministrator $leads,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Labels $labels,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly LeadSetup $setup,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/admin/channels/leads', name: 'xplaya_admin_channel_leads', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        $config = $this->leads->config();
        $problems = [];
        $test = ['mode' => 'sample', 'leadId' => '', 'answers' => self::SAMPLE, 'write' => false, 'result' => null, 'problem' => null];

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_channel_leads', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }
            if ($request->request->get('do') === 'setup') {
                $outcome = $this->setup->run($this->userContexts->fromToken($this->tokenStorage->getToken()));
                $flash = $request->getSession()->getFlashBag();
                if ($outcome['problems'] === []) {
                    $flash->add('success', implode(' ', ['Listo: los formularios y mensajes se guardan en Lead.', ...$outcome['done']]));
                }
                foreach ([...$outcome['problems'], ...$outcome['warnings']] as $warning) {
                    $flash->add('warning', $warning);
                }

                return new RedirectResponse($this->router->generate('xplaya_admin_channel_leads'));
            }
            if ($request->request->get('do') === 'test') {
                $test = $this->test($request);
            } else {
                $config = $this->fromForm($request);
                $outcome = $this->leads->save($config);
                $problems = $outcome['problems'];
                if ($problems === []) {
                    $flash = $request->getSession()->getFlashBag();
                    $flash->add('success', 'Configuración de formularios guardada.');
                    foreach ($outcome['warnings'] as $warning) {
                        $flash->add('warning', $warning);
                    }

                    return new RedirectResponse($this->router->generate('xplaya_admin_channel_leads'));
                }
            }
        }

        // Choosing another entity reloads the screen with that entity's fields.
        $chosen = (string) $request->query->get('entity', '');
        if ($chosen !== '' && $chosen !== $config->entityType && $request->isMethod('GET')) {
            $config = new LeadConfig($config->serviceUserId, $chosen, questions: array_fill_keys(array_keys($config->questions), ''), countryCode: $config->countryCode);
        }

        $questions = [];
        foreach ($config->questions as $question => $field) {
            $questions[] = ['question' => $question, 'field' => $field];
        }
        for ($i = 0; $i < self::BLANK_QUESTIONS; $i++) {
            $questions[] = ['question' => '', 'field' => ''];
        }

        return new Response($this->twig->render('@XplayaCore/admin/channels/leads.html.twig', [
            'config' => $config,
            'canSetUp' => !$this->leads->config()->isComplete(),
            'problems' => $problems,
            'questions' => $questions,
            'entities' => $this->entityOptions(),
            'fields' => $this->fieldOptions($config->entityType),
            'serviceUsers' => $this->leads->serviceUsers(),
            'test' => $test,
        ]), $problems !== [] ? 422 : 200);
    }

    private function fromForm(Request $request): LeadConfig
    {
        $text = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $post = $request->request->all();
        $filled = static fn (mixed $values): array => array_filter(array_map($text, is_array($values) ? $values : []), static fn (string $v): bool => $v !== '');

        $questions = [];
        foreach (is_array($post['question'] ?? null) ? $post['question'] : [] as $i => $question) {
            if ($text($question) !== '') {
                $questions[$text($question)] = $text($post['questionField'][$i] ?? '');
            }
        }

        return new LeadConfig(
            $text($post['serviceUserId'] ?? ''),
            $text($post['entityType'] ?? ''),
            $text($post['externalIdField'] ?? ''),
            $filled($post['fields'] ?? null),
            $questions,
            $filled($post['values'] ?? null),
            ltrim($text($post['countryCode'] ?? ''), '+'),
        );
    }

    /** @return array<string, mixed> */
    private function test(Request $request): array
    {
        $mode = $request->request->get('mode') === 'meta' ? 'meta' : 'sample';
        $leadId = trim((string) $request->request->get('leadId', ''));
        $text = (string) $request->request->get('answers', '');
        $write = $request->request->getBoolean('write');

        $answers = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            [$question, $answer] = array_pad(explode(':', $line, 2), 2, '');
            if (trim($question) !== '') {
                $answers[trim($question)] = trim($answer);
            }
        }

        return ['mode' => $mode, 'leadId' => $leadId, 'answers' => $text, 'write' => $write]
            + $this->leads->test($mode === 'meta' ? $leadId : null, $answers, $write);
    }

    /** @return array<string, string> entity name => label */
    private function entityOptions(): array
    {
        $options = [];
        foreach ($this->entities->all() as $name => $meta) {
            if (LeadFields::of($meta) !== []) {
                $options[$name] = $this->labels->entity($name);
            }
        }
        asort($options);

        return $options;
    }

    /** @return array<string, array{label: string, values: list<string>}> */
    private function fieldOptions(string $entityType): array
    {
        if (!$this->entities->has($entityType)) {
            return [];
        }
        $options = [];
        foreach (LeadFields::of($this->entities->get($entityType)) as $name => $field) {
            $options[$name] = [
                'label' => $this->labels->field($entityType, $name),
                'values' => array_map(static fn ($option): string => $option->value, $field->enumOptions),
            ];
        }

        return $options;
    }
}
