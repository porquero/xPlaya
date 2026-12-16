<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Migration;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Migration\SqlStatementSplitter;

/** PHP puro, sin base. */
final class SqlStatementSplitterTest extends TestCase
{
    public function test_splits_on_semicolons_and_drops_empty_statements(): void
    {
        $this->assertSame(
            ['ALTER TABLE a ADD x INT', 'UPDATE a SET x = 1'],
            (new SqlStatementSplitter())->split("ALTER TABLE a ADD x INT;\n\nUPDATE a SET x = 1;;\n"),
        );
    }

    public function test_ignores_comments_but_not_what_looks_like_one_inside_a_string(): void
    {
        $sql = "-- encabezado; con punto y coma\nINSERT INTO t VALUES ('a -- b; c', \"x;y\"); # otro; comentario\n/* bloque; */ SELECT `a;b`";

        $this->assertSame(
            ["INSERT INTO t VALUES ('a -- b; c', \"x;y\")", 'SELECT `a;b`'],
            (new SqlStatementSplitter())->split($sql),
        );
    }

    public function test_handles_escaped_and_doubled_quotes(): void
    {
        $sql = "INSERT INTO t VALUES ('it''s; ok'); INSERT INTO t VALUES ('a\\'b;c')";

        $this->assertSame(
            ["INSERT INTO t VALUES ('it''s; ok')", "INSERT INTO t VALUES ('a\\'b;c')"],
            (new SqlStatementSplitter())->split($sql),
        );
    }

    public function test_a_file_with_only_comments_has_no_statements(): void
    {
        $this->assertSame([], (new SqlStatementSplitter())->split("-- nada\n/* nada */\n"));
    }
}
