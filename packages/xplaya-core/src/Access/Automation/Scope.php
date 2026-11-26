<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * The record an action is "standing on": at first the record that triggered the
 * rule, and inside a forEachRelated each related record in turn. Expressions
 * read its fields.
 *
 * @internal Used by ActionRunner.
 */
final class Scope
{
    /** @param array<string, mixed> $record Logical field name => value, always with an "id". */
    public function __construct(
        public readonly string $entityName,
        public readonly string $recordId,
        public array $record,
    ) {
    }
}
