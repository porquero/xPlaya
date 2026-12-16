<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * A record chosen to link does not meet the selection rule of that relation.
 * Flows through the same catch of AccessException as every other save
 * rejection, and the external API maps it to 422.
 *
 * @api
 */
final class SelectionRuleException extends AccessException
{
    public function __construct(public readonly string $targetEntity, public readonly string $ruleName)
    {
        parent::__construct("El registro elegido no cumple la regla «{$ruleName}».");
    }
}
