<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/**
 * How a connector identifies itself to the external system. The secret itself
 * (token, key or password) is stored encrypted and is write-only; what is not
 * secret (the header name of an API key, the user of a basic login) is stored
 * apart so the screen can show it again.
 */
enum ConnectorAuthType: string
{
    case None = 'none';
    case Bearer = 'bearer';
    case ApiKey = 'apiKey';
    case Basic = 'basic';

    public function needsSecret(): bool
    {
        return $this !== self::None;
    }
}
