<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;

/**
 * InvalidArgumentException extends LogicException: a controller that catches
 * LogicException first turns every validation message into a 404.
 */
final class CatchOrderTest extends TestCase
{
    public function test_no_controller_catches_logic_exception_before_a_validation_error(): void
    {
        $offenders = [];
        foreach (glob(dirname(__DIR__, 4) . '/packages/xplaya-core/src/Http/Controller/*.php') as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match('/catch \(\\\\LogicException \$\w+\)\s*\{[^{}]*\}\s*catch \((?:\\\\InvalidArgumentException|Invalid\w+Exception)\b/', $source) === 1) {
                $offenders[] = basename($file);
            }
        }

        self::assertSame([], $offenders);
    }
}
