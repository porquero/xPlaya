<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;

/**
 * A `use` pointing to a class that does not exist passes `php -l` and only
 * fails when that line runs, usually on an error path nobody exercises.
 */
final class ImportedClassesExistTest extends TestCase
{
    public function test_every_imported_symfony_class_exists(): void
    {
        $root = dirname(__DIR__, 4) . '/packages/xplaya-core/src';
        $missing = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all('/^use (Symfony\\\\[A-Za-z0-9_\\\\]+)(?: as \w+)?;/m', (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $class) {
                if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
                    $missing[] = $file->getFilename() . ': ' . $class;
                }
            }
        }

        self::assertSame([], $missing);
    }
}
