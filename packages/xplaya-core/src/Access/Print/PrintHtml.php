<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

/**
 * Puts the three rendered parts of a template into one HTML document ready
 * for the PDF engine: the header and the footer are fixed blocks that repeat
 * on every page, inside margins that reserve exactly the height the template
 * declares; the body flows between them. `xp-page-number` (a CSS counter)
 * prints the page number wherever the template puts it; the PDF renderer
 * writes the total over an empty `xp-page-count` span.
 */
final class PrintHtml
{
    private const SIDE_MARGIN_MM = 15;

    private const MIN_VERTICAL_MARGIN_MM = 10;

    public static function compose(PrintTemplate $template, string $header, string $body, string $footer): string
    {
        $hasHeader = trim($header) !== '';
        $hasFooter = trim($footer) !== '';

        $headerHeight = $hasHeader ? $template->headerHeight : 0;
        $footerHeight = $hasFooter ? $template->footerHeight : 0;
        $top = max($headerHeight, self::MIN_VERTICAL_MARGIN_MM);
        $bottom = max($footerHeight, self::MIN_VERTICAL_MARGIN_MM);
        $side = self::SIDE_MARGIN_MM;

        $css = <<<CSS
@page { margin: {$top}mm {$side}mm {$bottom}mm {$side}mm; }
body { font-family: "DejaVu Sans", sans-serif; font-size: 10pt; margin: 0; }
.xp-header { position: fixed; top: -{$top}mm; left: 0; right: 0; height: {$headerHeight}mm; overflow: hidden; }
.xp-footer { position: fixed; bottom: -{$bottom}mm; left: 0; right: 0; height: {$footerHeight}mm; overflow: hidden; }
.xp-page-number:after { content: counter(page); }
CSS;

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . $css . '</style></head><body>'
            . ($hasHeader ? '<div class="xp-header">' . $header . '</div>' : '')
            . ($hasFooter ? '<div class="xp-footer">' . $footer . '</div>' : '')
            . '<div class="xp-body">' . $body . '</div></body></html>';
    }
}
