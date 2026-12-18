<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * The counters behind the autonumber fields: one per entity and field, with
 * its prefix, its zero padding and the number the next record gets.
 *
 * next() takes a number in a single statement the database evaluates, so two
 * records saved at the same moment never receive the same one. When it runs
 * inside a save's transaction and that save is undone, the number goes back
 * with it; outside one, a failed save leaves a gap, never a repeat.
 *
 * @api
 */
interface FieldSequenceGatewayInterface
{
    /** Creates the counter. Does nothing when it already exists. */
    public function create(string $entityName, string $fieldName, string $prefix, int $padLength, int $nextNumber): void;

    /** Takes the next number and returns the finished text (prefix + padded number). */
    public function next(string $entityName, string $fieldName): string;

    /** @return ?array{prefix: string, padLength: int, nextNumber: int} Null when the field has no counter. */
    public function find(string $entityName, string $fieldName): ?array;

    /** Changes the settings of an existing counter. */
    public function update(string $entityName, string $fieldName, string $prefix, int $padLength, int $nextNumber): void;
}
