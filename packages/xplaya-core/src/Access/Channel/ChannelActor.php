<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Contract\ServiceCredentialGatewayInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;

/** The service credential the records are written with: its roles say what the channels may touch. */
final class ChannelActor
{
    public function __construct(
        private readonly ChannelGatewayInterface $gateway,
        private readonly ServiceCredentialGatewayInterface $credentials,
    ) {
    }

    /** Null if that credential no longer exists or is not active. */
    public function for(string $serviceUserId): ?UserContext
    {
        if (!isset($this->gateway->serviceUsers()[$serviceUserId])) {
            return null;
        }

        return new UserContext($serviceUserId, $this->credentials->findRoleIds($serviceUserId), [], UserType::Service);
    }
}
