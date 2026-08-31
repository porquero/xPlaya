<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

/**
 * How a field relates to the per-role field security mechanism
 * (role_permission_field / FieldSecurityInterface) - see docs/04.
 *
 * - Standard: subject to FieldSecurity like any other field, default-deny
 *   if no role declares it. This is the ONLY category role_permission_field
 *   rows may reference (EntityDefinition::securableFields()) - includes
 *   assignedUserId, per docs/03 §2.5 ("a field like any other").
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
    case System = 'system';
    case Internal = 'internal';
}
