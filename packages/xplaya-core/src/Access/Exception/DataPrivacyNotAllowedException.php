<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * The actor lacks the `dataPrivacy` global permission for this entity type
 * (docs/08 §2). Separate from AccessDeniedException on purpose: this is not
 * a row/field-scope denial, it is the role-level gate that view/anonymize
 * personal-data operations require before either even looks at a row.
 */
final class DataPrivacyNotAllowedException extends AccessException
{
    public function __construct(string $entityType, string $action)
    {
        parent::__construct("Data privacy permission denied: {$action} on {$entityType}");
    }
}
