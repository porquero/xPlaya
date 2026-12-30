<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Xplaya\Core\Admin\AiSetup;

/** `ai_setup_pending()` - whether the instance still has no AI key. */
final class AiSetupExtension extends AbstractExtension
{
    public function __construct(private readonly AiSetup $setup)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('ai_setup_pending', $this->setup->isPending(...))];
    }
}
