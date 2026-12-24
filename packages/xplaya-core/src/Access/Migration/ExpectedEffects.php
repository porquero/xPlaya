<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Migration;

/**
 * What a set of migration files leaves behind in the schema, read from their
 * statements: the tables they create and the columns they add. It is how
 * "mark these as already applied" is checked against the real database before
 * anything is recorded.
 *
 * It only understands the simple, common forms (CREATE TABLE, DROP TABLE,
 * RENAME TABLE, and ADD / DROP / CHANGE / RENAME COLUMN inside an ALTER TABLE).
 * Anything else is ignored, so it can miss a gap but never invents one.
 */
final class ExpectedEffects
{
    /**
     * Columns an older file adds that schema.sql no longer creates. No file
     * drops them, so existing data is kept, but a new database never has them.
     */
    private const RETIRED_COLUMNS = ['xplaya_task' => ['actions', 'response']];

    /** @var array<string, true> */
    private array $tables = [];

    /** @var array<string, array<string, true>> table => column => true */
    private array $columns = [];

    /** @param list<MigrationFile> $files In application order. */
    public static function of(array $files): self
    {
        $effects = new self();
        foreach ($files as $file) {
            foreach ($file->statements as $statement) {
                $effects->read($statement);
            }
        }

        return $effects;
    }

    /** @return list<string> */
    public function tables(): array
    {
        return array_keys($this->tables);
    }

    /** @return array<string, list<string>> Table => columns added to it (and not dropped or retired later). */
    public function columns(): array
    {
        $out = [];
        foreach ($this->columns as $table => $columns) {
            $columns = array_diff_key($columns, array_flip(self::RETIRED_COLUMNS[$table] ?? []));
            if ($columns !== []) {
                $out[$table] = array_keys($columns);
            }
        }

        return $out;
    }

    private function read(string $statement): void
    {
        $sql = trim($statement);

        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $sql, $m) === 1) {
            $this->tables[strtolower($m[1])] = true;

            return;
        }
        if (preg_match('/^DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?`?(\w+)`?/i', $sql, $m) === 1) {
            $this->forget(strtolower($m[1]));

            return;
        }
        if (preg_match('/^RENAME\s+TABLE\s+`?(\w+)`?\s+TO\s+`?(\w+)`?/i', $sql, $m) === 1) {
            $this->forget(strtolower($m[1]));
            $this->tables[strtolower($m[2])] = true;

            return;
        }
        if (preg_match('/^ALTER\s+TABLE\s+`?(\w+)`?\s+(.*)$/is', $sql, $m) !== 1) {
            return;
        }

        $table = strtolower($m[1]);
        $body = $m[2];

        // One ALTER can carry several clauses; each is read on its own.
        if (preg_match_all('/\bADD\s+(?:COLUMN\s+)?(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s+\w/i', $body, $adds) > 0) {
            foreach ($adds[1] as $column) {
                if (!in_array(strtoupper($column), ['KEY', 'INDEX', 'UNIQUE', 'PRIMARY', 'CONSTRAINT', 'FULLTEXT', 'SPATIAL', 'FOREIGN', 'CHECK', 'PERIOD', 'SYSTEM'], true)) {
                    $this->columns[$table][strtolower($column)] = true;
                }
            }
        }
        if (preg_match_all('/\bDROP\s+COLUMN\s+(?:IF\s+EXISTS\s+)?`?(\w+)`?/i', $body, $drops) > 0) {
            foreach ($drops[1] as $column) {
                unset($this->columns[$table][strtolower($column)]);
            }
        }
        if (preg_match_all('/\b(?:CHANGE\s+(?:COLUMN\s+)?|RENAME\s+COLUMN\s+)`?(\w+)`?\s+(?:TO\s+)?`?(\w+)`?/i', $body, $renames, PREG_SET_ORDER) > 0) {
            foreach ($renames as $rename) {
                unset($this->columns[$table][strtolower($rename[1])]);
                $this->columns[$table][strtolower($rename[2])] = true;
            }
        }
    }

    private function forget(string $table): void
    {
        unset($this->tables[$table], $this->columns[$table]);
    }
}
