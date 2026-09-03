<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Exception\DataPrivacyNotAllowedException;
use Xplaya\Core\Access\UserContext;

/**
 * View and erase personal data (docs/08 §2). Deliberately outside
 * DataAccess: these two operations do not compose with row/field ACL the
 * same way ordinary reads/writes do (see DataPrivacy's own docblock), so
 * giving them their own facade keeps that asymmetry from leaking into the
 * general-purpose engine.
 */
interface DataPrivacyInterface
{
    /**
     * Gathers a record's personal-data fields for a subject-access request.
     * Requires only the `dataPrivacy` global permission - deliberately
     * bypasses row-scope and field-read permission, because the point of
     * this operation is to answer "what personal data do we hold on this
     * person", for any record, not just ones the actor could normally see.
     *
     * @return array<string, mixed> logical field name => value
     *
     * @throws DataPrivacyNotAllowedException actor lacks `dataPrivacy`
     * @throws AccessDeniedException          no such record
     */
    public function viewPersonalData(string $entityType, string $id, UserContext $actor): array;

    /**
     * Anonymizes a record's personal-data fields in place (the record
     * itself is kept - docs/08 §2 decision: anonymization, not deletion,
     * per Ley 21.719). Requires the `dataPrivacy` global permission AND,
     * per field, ordinary field-edit permission: a field the actor cannot
     * edit is skipped, not anonymized, and this does not fail the whole
     * operation (mirrors EspoCRM's own documented behaviour).
     *
     * @return array{anonymized: array<int, string>, skipped: array<int, string>}
     *
     * @throws DataPrivacyNotAllowedException actor lacks `dataPrivacy`
     * @throws AccessDeniedException          no such record
     */
    public function anonymizePersonalData(string $entityType, string $id, UserContext $actor): array;
}
