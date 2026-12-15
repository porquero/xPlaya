<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/**
 * Where the external system lives. A public connector may only reach public
 * addresses; a private one may also reach the internal network (never the
 * link-local range, where cloud providers keep their metadata service).
 * Only a platform administrator can pick or change it: it is the line that
 * keeps a delegated manager from pointing xPlaya at the internal network.
 */
enum ConnectorNetwork: string
{
    case Public = 'public';
    case Private = 'private';

    /** @return list<string> */
    public function allowedSchemes(): array
    {
        return $this === self::Public ? ['https'] : ['http', 'https'];
    }
}
