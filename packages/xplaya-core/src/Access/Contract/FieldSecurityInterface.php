<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

interface FieldSecurityInterface
{
    /**
     * @param array<int, string> $rolesWithAccessToThisRow
     * @return array<int, string>
     */
    public function readableFields(array $rolesWithAccessToThisRow, string $entityType): array;

    /**
     * @param array<int, string> $rolesWithAccessToThisRow
     * @return array<int, string>
     */
    public function editableFields(array $rolesWithAccessToThisRow, string $entityType): array;
}
