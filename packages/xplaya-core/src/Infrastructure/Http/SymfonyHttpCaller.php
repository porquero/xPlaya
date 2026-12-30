<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Http;

use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Access\Connector\OutboundResponse;
use Xplaya\Core\Access\Contract\HttpCallerInterface;
use Xplaya\Core\Access\Trial\TrialMode;

/**
 * Sends a call with Symfony's HTTP client, wrapped so the destination cannot
 * be the internal network unless the connector was declared private by a
 * platform administrator. The wrapper resolves the name itself and checks the
 * address it will really connect to, so a name that points inside is caught
 * too. Redirections are never followed: they would let an allowed host send us
 * to a forbidden one.
 */
final class SymfonyHttpCaller implements HttpCallerInterface
{
    /** What even a private connector may not reach: link-local, where cloud providers keep their metadata service. */
    public const ALWAYS_BLOCKED = ['169.254.0.0/16', 'fe80::/10'];

    /** Bytes of an answer that are read; the rest is dropped. */
    public const MAX_READ_BYTES = 1048576;

    /** Characters of the answer kept to show on screen or in a log. */
    public const EXCERPT_LENGTH = 2000;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly ?TrialMode $trial = null,
    ) {
    }

    public function send(OutboundRequest $request): OutboundResponse
    {
        $started = microtime(true);

        $client = $request->network === ConnectorNetwork::Private && !$this->trial?->isEnabled()
            ? new NoPrivateNetworkHttpClient($this->client, self::ALWAYS_BLOCKED)
            : new NoPrivateNetworkHttpClient($this->client);

        $options = [
            'headers' => $request->headers,
            'timeout' => $request->timeoutSeconds,
            'max_duration' => $request->timeoutSeconds,
            'max_redirects' => 0,
        ];
        if ($request->body !== null) {
            $options['body'] = $request->body;
        }

        try {
            $response = $client->request($request->method, $request->url, $options);
            $status = $response->getStatusCode();
            $retryAfter = $this->retryAfter($response->getHeaders(false)['retry-after'][0] ?? null);

            $read = '';
            foreach ($client->stream($response) as $chunk) {
                $read .= $chunk->getContent();
                if (strlen($read) >= self::MAX_READ_BYTES) {
                    $response->cancel();
                    break;
                }
            }
        } catch (ExceptionInterface $e) {
            return new OutboundResponse(0, '', $this->elapsed($started), $this->describe($e));
        }

        return new OutboundResponse($status, $this->excerpt($read), $this->elapsed($started), null, $retryAfter, $read);
    }

    private function describe(\Throwable $e): string
    {
        $message = $e->getMessage();

        // The exception text carries the whole URL, so the reason is said in our own words.
        if (str_contains($message, ' is blocked for ')) {
            return 'El destino no está permitido para este conector (red privada).';
        }

        return mb_substr($message, 0, 300);
    }

    private function excerpt(string $body): string
    {
        $body = mb_convert_encoding($body, 'UTF-8', 'UTF-8');

        return mb_substr($body, 0, self::EXCERPT_LENGTH);
    }

    private function retryAfter(?string $header): ?int
    {
        if ($header === null || $header === '') {
            return null;
        }
        if (ctype_digit($header)) {
            return min((int) $header, 86400);
        }
        $when = strtotime($header);

        return $when === false ? null : min(max($when - time(), 0), 86400);
    }

    private function elapsed(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
