<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/** @api */
final class Report
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $entityName,
        public readonly ReportDefinition $definition,
    ) {
    }
}
