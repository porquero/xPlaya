<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

/**
 * How a field relates to the per-role field security mechanism
 * (role_permission_field / FieldSecurityInterface) - see docs/04.
 *
 * - Standard: an ordinary business field. Readable and editable unless a
 *   role explicitly says otherwise - the same default EspoCRM uses. Roles
 *   restrict it; they do not have to enumerate it.
 * - Sensitive: the opposite default. Invisible unless a role explicitly
 *   grants it (creditLimit). Declared here, by the person adding the field
 *   and who therefore knows it is sensitive, instead of depending on every
 *   role's configuration being complete forever after.
 *
 * Standard and Sensitive are both governed by role_permission_field
 * (EntityDefinition::securableFields()); they differ only in what happens
 * when nobody said anything. See docs/08.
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
    case Sensitive = 'sensitive';
    case System = 'system';
    case Internal = 'internal';
}
