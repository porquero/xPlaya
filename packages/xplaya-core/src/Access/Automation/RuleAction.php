<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * One parsed action of a rule. Which properties apply depends on the type:
 *
 *   createRecord   - entity, assignments, alias, uniqueBy and uniqueWhileEmpty (optional)
 *   updateRecord   - relation (optional), entity (only with a linkParent relation), assignments, skipIfMissing
 *   adjustField    - relation (optional), entity (only with a linkParent relation), field, by, skipIfMissing
 *   sumToParent    - relation (a belongsTo to the parent), source (the field summed here), field (the parent's field), function (sum, count or avg)
 *   forEachRelated - relation, entity (only with a linkParent relation), actions, skipIfMissing, where (optional formula)
 *   addComment     - relation (optional), entity (only with a linkParent relation), comment, skipIfMissing
 *   callConnector  - connector, operation, assignments (params), onSuccess
 *   notify         - notify (who and whether by e-mail), title, comment (the optional body)
 *   reject         - message
 *
 * The parser guarantees that shape; the runner trusts it.
 */
final class RuleAction
{
    /**
     * @param array<int, Assignment> $assignments
     * @param array<int, RuleAction> $actions Nested actions of a forEachRelated.
     */
    public function __construct(
        public readonly ActionType $type,
        public readonly ?string $entity = null,
        public readonly ?string $relation = null,
        public readonly array $assignments = [],
        public readonly ?string $field = null,
        public readonly ?string $by = null,
        public readonly ?string $alias = null,
        public readonly bool $skipIfMissing = false,
        public readonly array $actions = [],
        public readonly ?string $message = null,
        /** @var array<int, string> createRecord only: fields that, equal to an existing record's, make the creation a silent no-op. */
        public readonly array $uniqueBy = [],
        /** @var array<int, string> createRecord only: the existing record only counts as a duplicate while all of these fields are still empty. */
        public readonly array $uniqueWhileEmpty = [],
        /** addComment only: the text, a literal or a formula (an Assignment whose field is unused). */
        public readonly ?Assignment $comment = null,
        /**
         * updateRecord only: who may answer the buttons this action offers.
         * Keys: all (bool), roles (list of ids), users (list of ids),
         * usersFormula (an expression giving a user id or a list of them).
         * Null means administrators only.
         *
         * @var ?array{all: bool, roles: array<int, string>, users: array<int, string>, usersFormula: ?string}
         */
        public readonly ?array $answerBy = null,
        public readonly ?string $connector = null,
        public readonly ?string $operation = null,
        public readonly array $onSuccess = [],
        /**
         * notify only: who is told and how. Keys: assigned (bool, the person
         * assigned to the scope record), users, teams, roles (lists of ids),
         * usersFormula (an expression giving a user id or a list of them) and
         * email (bool, also send an e-mail).
         *
         * @var ?array{assigned: bool, users: array<int, string>, teams: array<int, string>, roles: array<int, string>, usersFormula: ?string, email: bool}
         */
        public readonly ?array $notify = null,
        /** notify only: the title, a literal or a formula (an Assignment whose field is unused). */
        public readonly ?Assignment $title = null,
        /** sumToParent only: the field of the scope's entity that is summed. */
        public readonly ?string $source = null,
        /** sumToParent only: sum, count or avg. */
        public readonly ?string $aggregate = null,
        /** forEachRelated only: a formula read against each related record; only those where it holds are visited. */
        public readonly ?string $where = null,
    ) {
    }
}
