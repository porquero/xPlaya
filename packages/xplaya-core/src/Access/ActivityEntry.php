<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

/**
 * Una línea del historial de un registro, ya sin nada de la tabla: los
 * campos que cambió un 'updated' llegan como lista de nombres lógicos.
 *
 * @api
 */
final class ActivityEntry
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const DELETED = 'deleted';
    public const COMMENT = 'comment';
    public const AUTOMATION_COMMENT = 'automation_comment';

    /** @param array<int, string> $changedFields */
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $actorUserId,
        public readonly ?string $ruleId,
        public readonly ?string $body,
        public readonly array $changedFields,
        public readonly string $createdAt,
        public readonly string $parentType = '',
        public readonly string $parentId = '',
    ) {
    }
}
