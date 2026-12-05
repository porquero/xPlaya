<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Help;

/**
 * A help entry: a short guide for one process, shown in the side panel.
 *
 * The contexts it is offered on are never stored by hand: they are the
 * contexts declared on the entry itself plus the ones of each step, so
 * adding a step with a context is enough to make the entry appear there.
 */
final class HelpEntry
{
    public const ORIGIN_SEED = 'seed';

    public const ORIGIN_CUSTOM = 'custom';

    /**
     * @param list<string>   $roles         Role ids that see it; empty = every user.
     * @param list<string>   $entryContexts Contexts declared on the entry, besides its steps'.
     * @param list<HelpStep> $steps
     */
    public function __construct(
        public readonly string $id,
        public readonly string $key,
        public readonly string $title,
        public readonly string $summary,
        public readonly array $roles,
        public readonly array $entryContexts,
        public readonly array $steps,
        public readonly int $sortOrder,
        public readonly ?string $nextKey,
        public readonly string $origin,
        public readonly ?int $seedVersion,
        public readonly int $localVersion,
        public readonly bool $isActive,
    ) {
    }

    /** @return list<string> Entry contexts plus every step's, without repeats, in order of appearance. */
    public function contexts(): array
    {
        $contexts = $this->entryContexts;
        foreach ($this->steps as $step) {
            if ($step->context !== null) {
                $contexts[] = $step->context;
            }
        }

        return array_values(array_unique($contexts));
    }

    public function visibleToRoles(array $roleIds): bool
    {
        return $this->roles === [] || array_intersect($this->roles, $roleIds) !== [];
    }

    /** Same entry with other content, keeping its identity and bookkeeping. */
    public function withContent(self $content, int $localVersion, ?int $seedVersion, string $origin): self
    {
        return new self(
            $this->id,
            $this->key,
            $content->title,
            $content->summary,
            $content->roles,
            $content->entryContexts,
            $content->steps,
            $content->sortOrder,
            $content->nextKey,
            $origin,
            $seedVersion,
            $localVersion,
            $this->isActive,
        );
    }

    public function withActive(bool $isActive): self
    {
        return new self(
            $this->id, $this->key, $this->title, $this->summary, $this->roles, $this->entryContexts, $this->steps,
            $this->sortOrder, $this->nextKey, $this->origin, $this->seedVersion, $this->localVersion, $isActive,
        );
    }
}
