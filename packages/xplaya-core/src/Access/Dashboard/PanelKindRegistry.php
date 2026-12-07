<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/** The panel kinds this installation knows, by their `kind`. */
final class PanelKindRegistry
{
    /** @var array<string, PanelKind> */
    private array $kinds = [];

    /** @param iterable<PanelKind> $kinds */
    public function __construct(iterable $kinds)
    {
        foreach ($kinds as $kind) {
            $this->kinds[$kind->kind()] = $kind;
        }
    }

    public function has(string $kind): bool
    {
        return isset($this->kinds[$kind]);
    }

    /** @throws \LogicException When no such kind is registered. */
    public function get(string $kind): PanelKind
    {
        return $this->kinds[$kind] ?? throw new \LogicException(sprintf('No existe el tipo de panel "%s".', $kind));
    }

    /** @return array<string, PanelKind> */
    public function all(): array
    {
        return $this->kinds;
    }
}
