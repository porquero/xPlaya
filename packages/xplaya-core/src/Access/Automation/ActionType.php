<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * The closed catalogue of things a rule can do. Nothing outside this list can
 * be expressed in a rule: that is what lets an administrator (or an AI agent
 * writing on their behalf) define rules without being able to run code.
 *
 * Every action works from a "scope" record - at first, the record that
 * triggered the rule. forEachRelated moves the scope to each related record
 * in turn, so the actions inside it see that record's fields. Expressions
 * always read the scope record; the record an action modifies can be the
 * scope itself or one reached through a relation.
 */
enum ActionType: string
{
    /** Creates a record of any entity. */
    case CreateRecord = 'createRecord';

    /** Sets fields on the scope record, or on the records one relation away. */
    case UpdateRecord = 'updateRecord';

    /** Adds to (or subtracts from) a numeric field in one atomic statement. */
    case AdjustField = 'adjustField';

    /**
     * Recomputes a total on the parent record: the sum (or count, or average) of
     * a field over every record of the scope's entity that points to that
     * parent. It reads all of them each time, so a save, an edit and a delete
     * all leave the parent right, with no drift.
     */
    case SumToParent = 'sumToParent';

    /** Runs a list of actions once for each record of a relation. */
    case ForEachRelated = 'forEachRelated';

    /** Adds a comment to the history of the scope record, or of the records one relation away. */
    case AddComment = 'addComment';

    /**
     * Locks the scope record, or the records one relation away: while locked,
     * people can neither edit nor delete it. Rules still can (they run as the
     * system), so a locked record stays consistent.
     */
    case LockRecord = 'lockRecord';

    /** Unlocks the scope record, or the records one relation away. */
    case UnlockRecord = 'unlockRecord';

    /**
     * Asks an external system for one of the operations of a connector. It
     * only queues the call; a separate process sends it.
     */
    case CallConnector = 'callConnector';

    /**
     * Puts a notice in the inbox of people (and, if asked, sends them an
     * e-mail): the assigned person, chosen people, a team, a role, or whoever a
     * formula gives.
     */
    case Notify = 'notify';

    /**
     * Refuses the save that triggered the rule, with a message written for
     * the person who saved. Only meaningful in an atomic rule, where it rolls
     * the whole save back; put it before any action that writes.
     */
    case Reject = 'reject';
}
