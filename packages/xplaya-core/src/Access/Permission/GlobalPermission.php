<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Permission;

use Xplaya\Core\Access\Meta\FieldDefinition;

/**
 * Role-level permissions: the ones that hang off no entity at all, taken
 * from EspoCRM's own Role "Permissions" tab.
 *
 * They are a THIRD axis, alongside entity/action permissions and field
 * permissions. Nothing encloses them, so an unset one grants nothing -
 * there is no broader scope for it to inherit from, unlike a field, which
 * inherits from its entity.
 *
 * Assignment, DataPrivacy and (B015) Export are enforced today, because
 * those are the only ones whose subject already exists in the engine. The
 * rest are declared here on purpose: the catalogue is the design, and a
 * permission that exists in the model but has no consumer yet is honest,
 * while one that is enforced against a feature that does not exist is
 * theatre.
 *
 * @api
 */
enum GlobalPermission: string
{
    /**
     * Assign records to OTHER users.
     * all = anyone · team = users in the actor's teams · no = only themselves.
     * ENFORCED - see DataAccess.
     */
    case Assignment = 'assignment';

    /**
     * See other users' tasks, calendars and history.
     * all · team · no. Not enforced yet: needs the activity/calendar views.
     */
    case User = 'user';

    /**
     * View and erase (anonymize) personal data (FieldDefinition::$isPersonalData).
     * yes/no. ENFORCED - see Access\DataPrivacy.
     */
    case DataPrivacy = 'dataPrivacy';

    /**
     * Export records to CSV.
     * yes/no. ENFORCED (B015) - see Http\Controller\EntityExportController.
     */
    case Export = 'export';

    /**
     * Load records from a CSV file. yes/no. ENFORCED - see
     * Http\Controller\EntityImportPageController. Every row still goes
     * through the ordinary create/update permissions of the person importing.
     */
    case Import = 'import';

    /**
     * Print a record to PDF with one of the entity's print templates.
     * yes/no. ENFORCED - see Http\Controller\EntityPrintController. Being
     * able to print also requires being able to read the record.
     */
    case Print = 'print';

    /**
     * Edit, import and export the contextual help entries.
     * yes/no. ENFORCED - see Http\Controller\Help*Controller. An
     * administrator (isAdmin) manages the help without it; seeing the help
     * is not a permission at all, only the roles each entry lists.
     */
    case HelpManage = 'helpManage';

    /**
     * Lock and unlock records by hand (detail button and bulk action). An
     * administrator (isAdmin) can do it without the permission; the actor
     * also needs to be allowed to edit the record. The automation actions
     * lockRecord/unlockRecord are not gated by it: they run as the system.
     * yes/no. ENFORCED - see Http\RecordLockAccess.
     */
    case LockRecord = 'lockRecord';

    /**
     * Create, edit and delete the print templates. yes/no. ENFORCED - see
     * the PrintTemplate* controllers. Printing itself is `print`.
     */
    case PrintTemplateManage = 'printTemplateManage';

    /**
     * Create, edit, enable and delete automation rules and read their runs.
     * yes/no. ENFORCED - see the Automation* controllers.
     */
    case AutomationManage = 'automationManage';

    /**
     * Declare the external systems xPlaya talks to (connectors) and their
     * operations. yes/no. ENFORCED - see the Connector* controllers. Only a
     * platform administrator can declare a connector on the private network.
     */
    case ConnectorManage = 'connectorManage';

    /**
     * Reorder, show/hide and edit the navigation menu. yes/no. ENFORCED -
     * see the MenuAdmin* controllers.
     */
    case MenuManage = 'menuManage';

    /**
     * Press the action buttons of a record (and so give its answer) without
     * needing permission to edit the entity: reading the record is enough.
     * yes/no. ENFORCED - see DataAccess::answerAction(). Without it, buttons
     * are pressed by whoever may edit the button field, as before.
     */
    case ActionAnswer = 'actionAnswer';

    /** Mass-update records. yes/no. Not enforced yet: there is no mass update. */
    case MassUpdate = 'massUpdate';

    /** Use the group email accounts and their SMTP. yes/no. Not enforced yet: there is no email. */
    case GroupEmailAccount = 'groupEmailAccount';

    /** Manage the followers of a record. yes/no. Not enforced yet: there are no followers. */
    case FollowerManagement = 'followerManagement';

    /** Send messages to other users. all · team · no. Not enforced yet: there is no messaging. */
    case Message = 'message';

    /**
     * Which values this permission accepts. A boolean one stored as 'team'
     * is a configuration error, and the resolver refuses it rather than
     * guessing what was meant.
     *
     * @return array<int, GlobalPermissionValue>
     */
    public function allowedValues(): array
    {
        return match ($this) {
            self::Assignment, self::User, self::Message => [
                GlobalPermissionValue::No,
                GlobalPermissionValue::Team,
                GlobalPermissionValue::All,
            ],
            default => [
                GlobalPermissionValue::No,
                GlobalPermissionValue::Yes,
            ],
        };
    }

    /** Whether the engine acts on this permission today. */
    public function isEnforced(): bool
    {
        return match ($this) {
            self::Assignment, self::DataPrivacy, self::Export, self::Import, self::Print, self::HelpManage, self::LockRecord,
            self::PrintTemplateManage, self::AutomationManage, self::ConnectorManage, self::MenuManage, self::ActionAnswer => true,
            default => false,
        };
    }
}
