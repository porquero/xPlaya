<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Help;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Help\HelpText;

final class HelpTextTest extends TestCase
{
    public function test_the_three_marks_become_tags(): void
    {
        self::assertSame(
            'Entra a <strong>Caja</strong>, presiona <em>Nuevo</em> y copia <code>SKU-1</code>.',
            HelpText::toHtml('Entra a **Caja**, presiona *Nuevo* y copia `SKU-1`.'),
        );
    }

    public function test_any_other_markup_is_escaped(): void
    {
        $html = HelpText::toHtml('<script>alert(1)</script> <b>x</b> & "q"');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('&amp;', $html);
    }

    public function test_an_attribute_cannot_be_smuggled_through_a_mark(): void
    {
        $html = HelpText::toHtml('**"><img src=x onerror=alert(1)>**');

        self::assertStringNotContainsString('<img', $html);
        self::assertSame('<strong>&quot;&gt;&lt;img src=x onerror=alert(1)&gt;</strong>', $html);
    }

    public function test_marks_inside_code_are_left_alone(): void
    {
        self::assertSame('<code>**no**</code>', HelpText::toHtml('`**no**`'));
    }

    public function test_a_lone_asterisk_stays_text(): void
    {
        self::assertSame('2 * 3 = 6', HelpText::toHtml('2 * 3 = 6'));
    }
}
