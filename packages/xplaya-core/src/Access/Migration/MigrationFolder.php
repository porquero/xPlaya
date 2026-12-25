<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Migration;

/** The .sql files of the migrations folder, in the order they are applied. */
final class MigrationFolder
{
    /** @return list<MigrationFile> */
    public static function read(string $directory, SqlStatementSplitter $splitter = new SqlStatementSplitter()): array
    {
        if (!is_dir($directory)) {
            throw new MigrationFailedException(sprintf('No existe la carpeta de migraciones: %s', $directory));
        }

        $paths = glob(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        $names = array_map('basename', $paths);
        // "120-x" runs before "120b-x" and "93-x" before "120-x": natural order.
        usort($names, 'strnatcasecmp');

        $files = [];
        foreach ($names as $name) {
            $content = (string) file_get_contents(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name);
            // Same checksum whether git checked the file out with CRLF or LF.
            $content = str_replace("\r\n", "\n", $content);
            if (str_starts_with($content, "\xEF\xBB\xBF")) {
                $content = substr($content, 3);
            }
            $files[] = new MigrationFile($name, hash('sha256', $content), $splitter->split($content));
        }

        return $files;
    }
}
