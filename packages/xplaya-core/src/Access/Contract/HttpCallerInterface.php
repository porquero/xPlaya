<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Access\Connector\OutboundResponse;

/**
 * Makes one call to the outside. It never throws for what can go wrong on the
 * way (no network, timeout, an address that is not allowed): that comes back
 * as a response with status 0 and an error, because to the caller it is one
 * more outcome to classify, not a bug.
 *
 * The implementation is the one place that decides where a call may go. A
 * public connector reaches public addresses only; a private one may also
 * reach the internal network, but never the link-local range.
 */
interface HttpCallerInterface
{
    public function send(OutboundRequest $request): OutboundResponse;
}
