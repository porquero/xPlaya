<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/**
 * An event could not be processed. The message is stored and shown to the
 * administrator, so it must never quote what the person wrote, their data or a
 * token.
 */
final class ChannelEventFailedException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $permanent = false)
    {
        parent::__construct($message);
    }
}
