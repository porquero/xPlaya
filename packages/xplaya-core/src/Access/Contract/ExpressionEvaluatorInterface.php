<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Meta\EntityMeta;

/**
 * Evaluates ONE expression and returns its value.
 *
 * FormulaEvaluatorInterface runs a whole entity script ("field: expression"
 * per line) and returns the fields it computed. An automation rule needs
 * something smaller: the value of a single expression - a yes/no for a
 * condition, a number for an adjustment, a value for an assignment. Same
 * language, same fixed catalogue of functions, same security boundary (no
 * free PHP); one expression instead of a script.
 *
 * Besides the record's own fields as variables, an expression in a rule can
 * use:
 *
 *   previous('field') - the triggering record's field BEFORE this save
 *   target('field')   - the triggering record's field as it is now; the way
 *                       to reach it from inside a forEachRelated, where the
 *                       variables are those of the related record
 *   created['alias']  - the id of a record created by an earlier action
 *
 * Outside a rule, previous() and target() are errors.
 *
 * A field's default expression (for a NEW record) can use two more:
 *
 *   currentUser()                  - the id of the person saving
 *   lookup('Entity', {field: v})   - the id of the newest record of that
 *                                    entity matching every filter, or null;
 *                                    read with the permissions of the person
 *                                    saving, never more
 *   lookup('Entity', {field: v}, 'other')
 *                                  - the same, but the value of the field
 *                                    "other" of that record instead of its id
 *
 * lookup() is also available in the conditions and expressions of an
 * automation rule, where it reads as the system actor (so a parameter table
 * is readable whoever triggered the rule). currentUser() is not.
 * Anywhere else those are errors.
 */
interface ExpressionEvaluatorInterface
{
    /**
     * @param array<string, mixed> $record The scope record, logical field name => value.
     * @param array{previous?: array<string, mixed>, target?: array<string, mixed>, created?: array<string, string>, currentUserId?: string, lookup?: \Closure(string, array<string, mixed>, ?string): mixed} $context
     * @throws \Xplaya\Core\Access\Exception\FormulaException On any failure; never returns a partial or silently null result for a broken expression.
     */
    public function evaluateExpression(string $expression, EntityMeta $meta, array $record, array $context = []): mixed;

    /**
     * Parses the expression without running it, so a typo is found when the
     * rule is saved and not the first time a record triggers it.
     *
     * @throws \Xplaya\Core\Access\Exception\FormulaException
     */
    public function validateExpression(string $expression, EntityMeta $meta): void;
}
