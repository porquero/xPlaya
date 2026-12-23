<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Xplaya\Core\Access\Channel\ChannelInbox;

/**
 * The public address Meta calls. There is no login: a GET proves itself with
 * the verification token and a POST with the signature of its body. It only
 * queues; the processing happens after answering, or in the cron.
 */
#[AsController]
final class MetaWebhookController
{
    private const MAX_BODY = 1048576;

    public function __construct(private readonly ChannelInbox $inbox)
    {
    }

    #[Route(path: '/webhooks/meta', name: 'xplaya_webhook_meta', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->inbox->isEnabled()) {
            throw new NotFoundHttpException('Not found.');
        }

        return $request->isMethod('POST') ? $this->receive($request) : $this->verify($request);
    }

    private function verify(Request $request): Response
    {
        // PHP turns the dots of "hub.verify_token" into underscores.
        $mode = (string) $request->query->get('hub_mode', '');
        $token = (string) $request->query->get('hub_verify_token', '');
        if ($mode !== 'subscribe' || !$this->inbox->acceptsVerifyToken($token)) {
            return $this->text('Forbidden', Response::HTTP_FORBIDDEN);
        }

        return $this->text((string) $request->query->get('hub_challenge', ''));
    }

    private function receive(Request $request): Response
    {
        $raw = $request->getContent();
        if (strlen($raw) > self::MAX_BODY) {
            return $this->text('Payload too large', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        if (!$this->inbox->acceptsSignature($raw, $request->headers->get('X-Hub-Signature-256'))) {
            return $this->text('Forbidden', Response::HTTP_FORBIDDEN);
        }

        $body = json_decode($raw, true);
        if (!is_array($body)) {
            return $this->text('Bad request', Response::HTTP_BAD_REQUEST);
        }
        $this->inbox->receive($body);

        return $this->text('EVENT_RECEIVED');
    }

    private function text(string $content, int $status = Response::HTTP_OK): Response
    {
        return new Response($content, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
