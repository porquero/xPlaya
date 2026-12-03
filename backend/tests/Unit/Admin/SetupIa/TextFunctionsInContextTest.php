<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin\SetupIa;

use PHPUnit\Framework\TestCase;

/** The planner only knows the formula functions the context block it receives declares. */
final class TextFunctionsInContextTest extends TestCase
{
    public function test_the_context_declares_every_text_function_so_the_planner_can_use_them(): void
    {
        $context = file_get_contents(dirname(__DIR__, 5) . '/packages/xplaya-core/src/Resources/setup_ia/prompt-contexto.md');
        self::assertIsString($context);

        foreach (['left(', 'substr(', 'word(', 'len(', 'replace(', 'alnum('] as $function) {
            self::assertStringContainsString('`' . $function, $context, $function);
        }
    }
}
