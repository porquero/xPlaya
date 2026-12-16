<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Migration;

/**
 * Splits the text of a .sql file into the statements it holds, so each one
 * can be run (and reported) on its own. It understands what a ';' inside a
 * string, an identifier in backticks or a comment is not a separator, which
 * is all the migrations of this project need. It does not understand
 * DELIMITER blocks (stored routines): a file that needs one is not a
 * migration this runner can run.
 */
final class SqlStatementSplitter
{
    /** @return list<string> Statements without their closing ';' and without empty ones. */
    public function split(string $sql): array
    {
        $statements = [];
        $current = '';
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            // "-- " and "#" comments run to the end of the line.
            if (($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) || $char === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                continue;
            }

            // Block comment. "/*! ... */" is kept: MariaDB runs what is inside.
            if ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                if (($sql[$i + 2] ?? '') === '!') {
                    $current .= substr($sql, $i, $end - $i);
                }
                $i = $end;
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $end = $this->closingQuote($sql, $i, $length);
                $current .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }

            if ($char === ';') {
                $this->push($statements, $current);
                $current = '';
                $i++;
                continue;
            }

            $current .= $char;
            $i++;
        }

        $this->push($statements, $current);

        return $statements;
    }

    /** Position just after the quote that closes the one opened at $start. */
    private function closingQuote(string $sql, int $start, int $length): int
    {
        $quote = $sql[$start];
        $i = $start + 1;

        while ($i < $length) {
            $char = $sql[$i];
            // A backslash escapes inside '...' and "...", never inside `...`.
            if ($char === '\\' && $quote !== '`') {
                $i += 2;
                continue;
            }
            if ($char === $quote) {
                // A doubled quote is a literal quote, not the end.
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;
                    continue;
                }

                return $i + 1;
            }
            $i++;
        }

        return $length;
    }

    /** @param list<string> $statements */
    private function push(array &$statements, string $statement): void
    {
        $statement = trim($statement);
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }
}
