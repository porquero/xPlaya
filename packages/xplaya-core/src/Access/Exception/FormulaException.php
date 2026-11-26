<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * A computed field's formula failed - either FormulaEvaluatorInterface::
 * validate() rejected it when an administrator saved it (bad syntax, a
 * reference to a field that does not exist), or evaluate() failed while
 * DataAccess::create()/update() was applying it to a real record
 * Either way the whole write is aborted before anything
 * reaches the database - a broken formula must be loud, never silently
 * skipped or left null.
 *
 * Extends AccessException on purpose, even though this is not a
 * permission failure: that base class is really "the engine rejected
 * this write for a reason the UI should show inline", which is exactly
 * what EntityCreatePageController/EntityEditPageController's existing
 * `catch (AccessException $e)` already does - re-rendering the form with
 * $e->getMessage() instead of a raw 500. Making FormulaException a
 * sibling of FieldNotAllowedException gets that for free.
 *
 * @api
 */
final class FormulaException extends AccessException
{
}
