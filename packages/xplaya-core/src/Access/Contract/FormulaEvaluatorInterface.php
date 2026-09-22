<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Meta\EntityMeta;

/**
 * The seam into a real expression-language engine for computed fields -
 * Infrastructure/Formula/SymfonyFormulaEvaluator wraps
 * Symfony's ExpressionLanguage. Lives in Access/Contract for the same
 * reason SchemaLockInterface/SchemaJobDispatcherInterface do (regla 13,
 * CLAUDE.md): DataAccess and Admin\SchemaSynchronizer evaluate a script
 * through this contract and never import Symfony's ExpressionLanguage
 * themselves.
 *
 * A "script" here is one text blob, one per entity, evaluated on BOTH
 * create() and update() (EntityMeta::$formula, B032 - hasta entonces
 * había un script separado por evento) - NOT one expression per
 * field. Each non-blank, non-comment (`#`) line is "campoLógico:
 * expresión"; a script can set as many of the entity's fields as it wants
 * in one place, evaluated top to bottom, each line seeing the results of
 * the ones before it. This is deliberately closer to EspoCRM's Formula (one
 * script per entity per hook) than to "one cell per field" - a field-by-
 * field UI is not maintainable once an entity has more than a couple of
 * computed fields (Cristian's own correction to the first cut of
 * this feature).
 *
 * The security model does not live in a text file of "allowed function
 * names" - it lives in the fact that the concrete implementation's
 * ExpressionLanguage instance has a fixed, code-reviewed catalogue of
 * registered functions, and the line format itself only ever produces
 * "assign this field the result of this expression" - never a loop, never
 * a class, never I/O beyond the one deliberate, documented exception
 * (related() - see SymfonyFormulaEvaluator's docblock).
 */
interface FormulaEvaluatorInterface
{
    /**
     * Evaluates every line of $script against a record about to be
     * written, in the order the lines appear.
     *
     * @param array<string, mixed> $record Logical field name => value,
     *        the record as DataAccess is about to write it - already
     *        includes id/audit columns for create(), and the merge of
     *        the existing row with this call's changes for update().
     * @return array<string, mixed> Logical field name => computed value,
     *         one entry per line, in script order.
     * @throws \Xplaya\Core\Access\Exception\FormulaException on any
     *         failure - a malformed line, an unknown variable, a
     *         related() call on an unsupported relation, a type error.
     *         Never silently drops a line or returns a partial result.
     */
    public function evaluate(string $script, EntityMeta $meta, array $record): array;

    /**
     * Parses every line of $script without evaluating it against real
     * data, so an administrator learns about a malformed line, a syntax
     * error, or a reference to a field that does not exist on $meta the
     * moment they save it - not the first time a record happens
     * to trigger it.
     *
     * @throws \Xplaya\Core\Access\Exception\FormulaException
     */
    public function validate(string $script, EntityMeta $meta): void;
}
