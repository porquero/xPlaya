<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

use Xplaya\Core\Access\Contract\FieldSecurityInterface;

/**
 * How a field relates to the per-role field security mechanism
 * (role_permission_field / FieldSecurityInterface) - see docs/04.
 *
 * - Standard: an ordinary business field, governed by role_permission_field.
 *   A role granted the entity reaches it; the administrator narrows it with
 *   an explicit exception. See docs/08.
 * - Deprecated: a field that WAS standard and has been retired. Its column
 *   and its data are still there - it is simply no longer returned, no
 *   longer writable, and no longer offered anywhere. This is what makes
 *   "change a field's type" possible without MODIFY COLUMN: the new field
 *   is created alongside, backfilled, references are repointed, and the old
 *   one is deprecated rather than dropped, until the administrator confirms
 *   the retirement. Expand and contract, with the contraction deliberate.
 *   See docs/10.
 * - System: audit/bookkeeping fields (id, createdAt, modifiedAt,
 *   createdById, modifiedById, deleted) that DataAccess always returns and
 *   that no role can independently hide - matching EspoCRM, where these are
 *   not offered as togglable rows in the field-permission grid at all.
 * - Internal: never leaves the access layer through the generic CRUD path,
 *   regardless of role (e.g. User.passwordHash) - only a dedicated,
 *   narrowly-scoped service (a future auth module) touches it directly.
 */
enum FieldVisibility: string
{
    case Standard = 'standard';
    case Deprecated = 'deprecated';
    case System = 'system';
    case Internal = 'internal';
}
