<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

final class PrintedDocument
{
    public function __construct(
        /** Safe to use in a Content-Disposition header: letters, digits, dot, dash and underscore. */
        public readonly string $fileName,
        public readonly string $pdf,
    ) {
    }
}
