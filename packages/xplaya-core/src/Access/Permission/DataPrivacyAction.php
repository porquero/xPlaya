<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Permission;

/**
 * The two operations the `dataPrivacy` global permission gates (docs/08 §2).
 * Deliberately separate from Action: these are not CRUD, they read/write
 * across the whole personal-data field set of a record at once, and the
 * permission that gates them is a role permission, not a field permission.
 */
enum DataPrivacyAction: string
{
    case View = 'view';
    case Anonymize = 'anonymize';
}
