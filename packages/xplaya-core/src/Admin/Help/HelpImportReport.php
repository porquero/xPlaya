<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\Help;

/** What an import did (or, in a dry run, would do), entry by entry and in total. */
final class HelpImportReport
{
    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const KEPT = 'kept';

    public const UNCHANGED = 'unchanged';

    /** @var list<array{key: string, status: string, message: string}> */
    private array $items = [];

    /** @var list<string> */
    private array $notInFile = [];

    public function __construct(public readonly bool $dryRun)
    {
    }

    public function add(string $key, string $status, string $message): void
    {
        $this->items[] = ['key' => $key, 'status' => $status, 'message' => $message];
    }

    /** @param list<string> $descriptions */
    public function setNotInFile(array $descriptions): void
    {
        $this->notInFile = $descriptions;
    }

    /** @return list<array{key: string, status: string, message: string}> */
    public function items(): array
    {
        return $this->items;
    }

    /** @return list<string> Entries that are in the base but not in the file; they were kept. */
    public function notInFile(): array
    {
        return $this->notInFile;
    }

    public function count(string $status): int
    {
        return count(array_filter($this->items, static fn (array $i): bool => $i['status'] === $status));
    }
}
