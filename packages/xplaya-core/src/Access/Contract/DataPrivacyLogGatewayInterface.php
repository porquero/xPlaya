<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Permission\DataPrivacyAction;

/**
 * The audit trail behind viewing/anonymizing personal data (docs/08 §2):
 * who did what, on which record, to which fields, and when. Insert-only by
 * design - there is no update()/delete() here, because an audit log that
 * can be edited is not an audit log.
 */
interface DataPrivacyLogGatewayInterface
{
    /**
     * @param array<int, string> $fields logical field names actually affected
     */
    public function record(
        string $id,
        string $entityType,
        string $entityId,
        DataPrivacyAction $action,
        array $fields,
        string $userId,
    ): void;
}
