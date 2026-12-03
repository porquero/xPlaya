<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Print\PrintRenderException;

interface PdfRendererInterface
{
    /**
     * @param string $paperSize One of PrintTemplate::PAPER_SIZES.
     * @param string $orientation One of PrintTemplate::ORIENTATIONS.
     * @return string The PDF file.
     * @throws PrintRenderException
     */
    public function render(string $html, string $paperSize, string $orientation): string;
}
