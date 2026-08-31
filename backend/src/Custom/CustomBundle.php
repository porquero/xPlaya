<?php

declare(strict_types=1);

namespace App\Custom;

use App\Custom\DependencyInjection\CustomExtension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Everything specific to this client/vertical: extra entities, extra
 * services, and decorators that change core behaviour without editing core.
 *
 * It is a bundle rather than a plain folder so that, the day a client's
 * customisation deserves its own release cycle, extracting it into its own
 * Composer package is a move, not a rewrite.
 */
final class CustomBundle extends Bundle
{
    public function getContainerExtension(): ?ExtensionInterface
    {
        return new CustomExtension();
    }
}
