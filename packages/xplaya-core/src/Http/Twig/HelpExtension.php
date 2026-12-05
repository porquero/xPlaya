<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Twig;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Xplaya\Core\Http\HelpPanel;

/**
 * Exposes Http\HelpPanel to _app_layout.html.twig: a single `help_panel()`
 * with the data of the panel for the page being rendered, or null when the
 * screen has no help. Worked out once per request (and forgotten between
 * requests, for servers that keep the process alive).
 */
final class HelpExtension extends AbstractExtension implements ResetInterface
{
    private ?Request $cachedFor = null;

    /** @var array{context: string, matching: list<string>, all: list<string>, entries: array<string, array<string, mixed>>}|null|false */
    private array|null|false $cached = false;

    public function __construct(
        private readonly HelpPanel $panel,
        private readonly RequestStack $requests,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('help_panel', $this->panel(...))];
    }

    /** @return array{context: string, matching: list<string>, all: list<string>, entries: array<string, array<string, mixed>>}|null */
    public function panel(): ?array
    {
        $request = $this->requests->getMainRequest();
        if ($this->cached === false || $this->cachedFor !== $request) {
            $this->cachedFor = $request;
            $this->cached = $request === null ? null : $this->panel->forRequest($request);
        }

        return $this->cached;
    }

    public function reset(): void
    {
        $this->cached = false;
        $this->cachedFor = null;
    }
}
