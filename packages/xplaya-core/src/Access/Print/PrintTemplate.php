<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

/**
 * One print template of an entity: three Twig/HTML parts (header and footer
 * repeat on every page, the body flows) plus the paper they are printed on.
 * Plain data - it is read from and written to xplaya_print_template as it is.
 */
final class PrintTemplate
{
    public const PAPER_SIZES = ['A4', 'Letter', 'Legal'];

    public const ORIENTATIONS = ['portrait', 'landscape'];

    public function __construct(
        public readonly string $id,
        public readonly string $entityName,
        public readonly string $name,
        public readonly ?string $headerHtml,
        public readonly string $body,
        public readonly ?string $footerHtml,
        public readonly string $paperSize,
        public readonly string $orientation,
        /** Millimetres reserved at the top of every page for the header. */
        public readonly int $headerHeight,
        /** Millimetres reserved at the bottom of every page for the footer. */
        public readonly int $footerHeight,
        public readonly ?string $fileNamePattern,
        public readonly bool $isActive,
        public readonly int $sortOrder,
    ) {
    }
}
