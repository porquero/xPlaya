<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * One "field = value" of a createRecord or updateRecord action. The value is
 * either a literal, taken as written, or a formula evaluated against the
 * scope record.
 */
final class Assignment
{
    public function __construct(
        public readonly string $field,
        public readonly bool $isFormula,
        public readonly mixed $value,
    ) {
    }
}
