<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Formula;

use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;

/**
 * The fixed, code-reviewed function catalogue computed fields can call
 * (docs/19) - this IS the security boundary FormulaEvaluatorInterface's
 * docblock describes, not a list checked at runtime against a text file.
 * Adding a function means adding a case here, reviewed like any other
 * code change; nothing an administrator types into a formula can reach
 * anything not registered on this provider (or on
 * SymfonyFormulaEvaluator's own related() registration).
 *
 * Every compiler callback below throws: this provider is only ever used
 * with ExpressionLanguage::evaluate(), never ::compile(), so the
 * compiled-PHP-source path is deliberately unreachable dead code rather
 * than a second, unaudited implementation of each function.
 */
final class ComputedFieldFunctions implements ExpressionFunctionProviderInterface
{
    public function getFunctions(): array
    {
        return [
            ExpressionFunction::fromPhp('strtoupper', 'upper'),
            ExpressionFunction::fromPhp('strtolower', 'lower'),
            ExpressionFunction::fromPhp('trim'),
            ExpressionFunction::fromPhp('abs'),
            ExpressionFunction::fromPhp('round'),
            new ExpressionFunction(
                'coalesce',
                static fn (): string => throw new \LogicException('coalesce() is not compilable - evaluate() only.'),
                static function (array $values, mixed ...$candidates): mixed {
                    foreach ($candidates as $candidate) {
                        if ($candidate !== null && $candidate !== '') {
                            return $candidate;
                        }
                    }

                    return null;
                },
            ),
            new ExpressionFunction(
                'now',
                static fn (): string => throw new \LogicException('now() is not compilable - evaluate() only.'),
                // Mismo formato que MySQL DATETIME - lo que
                // RowMapper/PDO ya esperan para un FieldType::DateTime.
                static fn (array $values): string => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ),
        ];
    }
}
