<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Channel\AgentConfig;
use Xplaya\Core\Access\Contract\AiProviderInfoInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\AgentAdministrator;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\LocaleContext;

/**
 * GET/POST /admin/channels/agent - the agent that answers Messenger and
 * Instagram, a trial that sends nothing, and the conversations. Administrators only.
 */
#[AsController]
final class ChannelAgentPageController
{
    public function __construct(
        private readonly AgentAdministrator $agents,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Labels $labels,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly AiProviderInfoInterface $ai,
        private readonly LocaleContext $locale,
    ) {
    }

    #[Route(path: '/admin/channels/agent', name: 'xplaya_admin_channel_agent', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        $config = $this->agents->config();
        $problems = [];
        $test = ['message' => 'Hola, ¿me pueden dar más información?', 'reply' => null, 'values' => [], 'problem' => null];

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_channel_agent', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }
            $do = (string) $request->request->get('do');
            if ($do === 'test') {
                $message = (string) $request->request->get('message', '');
                $test = ['message' => $message] + $this->agents->test($message);
            } elseif ($do === 'reactivate') {
                $this->agents->reactivate((string) $request->request->get('conversation', ''));

                return $this->back($request, 'El agente volverá a responder esa conversación.');
            } else {
                $config = $this->fromForm($request);
                $problems = $this->agents->save($config);
                if ($problems === []) {
                    return $this->back($request, 'Configuración del agente guardada.');
                }
            }
        }

        $destination = $this->agents->destination();
        $known = $destination->entityType !== '' && $this->entities->has($destination->entityType);
        $fieldLabels = [];
        foreach ($test['values'] as $name => $value) {
            $fieldLabels[$name] = $known ? $this->labels->field($destination->entityType, $name) : $name;
        }

        return new Response($this->twig->render('@XplayaCore/admin/channels/agent.html.twig', [
            'config' => $config,
            'template' => AgentConfig::template($this->locale->current()),
            'generalModel' => $this->ai->describe(),
            'problems' => $problems,
            'people' => $this->agents->people(),
            'efforts' => AgentConfig::EFFORTS,
            'destination' => $known && $destination->isComplete() ? $this->labels->entity($destination->entityType) : null,
            'entityType' => $destination->entityType,
            'missingValues' => $known ? $this->agents->missingValues() : [],
            'conversations' => $this->agents->recent(),
            'test' => $test,
            'fieldLabels' => $fieldLabels,
        ]), $problems !== [] ? 422 : 200);
    }

    private function fromForm(Request $request): AgentConfig
    {
        $text = static fn (string $key): string => trim((string) $request->request->get($key, ''));

        return new AgentConfig(
            $text('instructions'),
            $text('model') !== '' ? $text('model') : AgentConfig::DEFAULT_MODEL,
            $text('effort'),
            (int) $text('dailyLimit'),
            $text('notifyUserId'),
            $text('disclosure'),
        );
    }

    private function back(Request $request, string $message): RedirectResponse
    {
        $request->getSession()->getFlashBag()->add('success', $message);

        return new RedirectResponse($this->router->generate('xplaya_admin_channel_agent'));
    }
}
