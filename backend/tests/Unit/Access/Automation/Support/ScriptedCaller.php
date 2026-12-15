<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation\Support;

use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Access\Connector\OutboundResponse;
use Xplaya\Core\Access\Contract\HttpCallerInterface;

/** Answers each request with the next scripted response, or a plain 200. */
final class ScriptedCaller implements HttpCallerInterface
{
    /** @var list<OutboundRequest> */
    public array $sent = [];

    /** @var list<OutboundResponse> */
    public array $script = [];

    public function send(OutboundRequest $request): OutboundResponse
    {
        $this->sent[] = $request;

        return array_shift($this->script) ?? new OutboundResponse(200, '{}', 3);
    }
}
