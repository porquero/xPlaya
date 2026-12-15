<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Import;

/**
 * What an import did, row by row. Row numbers are the ones a person sees in
 * the spreadsheet: the header is row 1, the first record is row 2.
 *
 * @api
 */
final class ImportReport
{
    public int $created = 0;

    public int $updated = 0;

    /** @var list<array{row: int, message: string}> */
    public array $errors = [];

    /** @param list<string> $ignoredColumns Headers that matched no field and were not imported. */
    public function __construct(public readonly array $ignoredColumns = [])
    {
    }

    public function fail(int $row, string $message): void
    {
        $this->errors[] = ['row' => $row, 'message' => $message];
    }

    public function failed(): int
    {
        return count($this->errors);
    }

    public function processed(): int
    {
        return $this->created + $this->updated + $this->failed();
    }
}
