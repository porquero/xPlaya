<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Print;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Print\PrintHtml;
use Xplaya\Core\Access\Print\PrintTemplate;

final class PrintHtmlTest extends TestCase
{
    private function template(int $header = 30, int $footer = 20): PrintTemplate
    {
        return new PrintTemplate('t1', 'Venta', 'X', null, 'b', null, 'A4', 'portrait', $header, $footer, null, true, 1);
    }

    public function test_header_and_footer_reserve_their_height_in_the_page_margins(): void
    {
        $html = PrintHtml::compose($this->template(), '<b>H</b>', 'BODY', '<i>F</i>');

        self::assertStringContainsString('@page { margin: 30mm 15mm 20mm 15mm; }', $html);
        self::assertStringContainsString('<div class="xp-header"><b>H</b></div>', $html);
        self::assertStringContainsString('<div class="xp-footer"><i>F</i></div>', $html);
        self::assertStringContainsString('<div class="xp-body">BODY</div>', $html);
    }

    public function test_a_missing_header_or_footer_takes_no_space_and_prints_no_block(): void
    {
        $html = PrintHtml::compose($this->template(60, 60), '  ', 'BODY', '');

        self::assertStringContainsString('@page { margin: 10mm 15mm 10mm 15mm; }', $html);
        self::assertStringNotContainsString('<div class="xp-header">', $html);
        self::assertStringNotContainsString('<div class="xp-footer">', $html);
    }
}
