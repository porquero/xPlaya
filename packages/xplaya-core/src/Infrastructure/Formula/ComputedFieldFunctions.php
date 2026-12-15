<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Formula;

use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;
use Xplaya\Core\Access\MatrixValue;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Access\Text\DateOps;
use Xplaya\Core\Access\Text\TextOps;

/**
 * The fixed, code-reviewed function catalogue computed fields can call -
 * this IS the security boundary FormulaEvaluatorInterface's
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
            ...$this->textFunctions(),
            ...$this->dateFunctions(),
            ...$this->actionFunctions(),
        ];
    }

    /**
     * Reading an action matrix: chosenAction(actions) is the code of the button
     * that was pressed (null while none is), and actionCell(actions, 'approve',
     * 'value') is one cell of one action (null when there is no such action).
     *
     * @return list<ExpressionFunction>
     */
    private function actionFunctions(): array
    {
        return [
            self::textFunction('chosenAction', static fn (array $values, mixed $rows = null): ?string => MatrixValue::selectedCode(MatrixValue::decode($rows))),
            self::textFunction('actionCell', static function (array $values, mixed $rows = null, mixed $code = null, mixed $column = null): mixed {
                foreach (MatrixValue::decode($rows) as $row) {
                    if (($row[MatrixColumn::ACTION_CODE] ?? null) === $code) {
                        return $row[(string) $column] ?? null;
                    }
                }

                return null;
            }),
        ];
    }

    /**
     * Date arithmetic; the behaviour lives in DateOps. diffMinutes(from, to)
     * and diffDays(from, to) are positive when `to` is later than `from`.
     *
     * @return list<ExpressionFunction>
     */
    private function dateFunctions(): array
    {
        return [
            self::textFunction('addMinutes', static fn (array $values, mixed $date = null, mixed $n = null): ?string => DateOps::addMinutes($date, $n)),
            self::textFunction('addHours', static fn (array $values, mixed $date = null, mixed $n = null): ?string => DateOps::addHours($date, $n)),
            self::textFunction('addDays', static fn (array $values, mixed $date = null, mixed $n = null): ?string => DateOps::addDays($date, $n)),
            self::textFunction('diffMinutes', static fn (array $values, mixed $from = null, mixed $to = null): ?int => DateOps::diffMinutes($from, $to)),
            self::textFunction('diffDays', static fn (array $values, mixed $from = null, mixed $to = null): ?int => DateOps::diffDays($from, $to)),
        ];
    }

    /**
     * Pure text functions; the behaviour lives in TextOps so print templates
     * use the very same rules.
     *
     * @return list<ExpressionFunction>
     */
    private function textFunctions(): array
    {
        return [
            self::textFunction('left', static fn (array $values, mixed $text = null, mixed $n = null): string => TextOps::left($text, $n)),
            self::textFunction('substr', static fn (array $values, mixed $text = null, mixed $start = null, mixed $length = null): string => TextOps::substr($text, $start, $length)),
            self::textFunction('word', static fn (array $values, mixed $text = null, mixed $n = null): string => TextOps::word($text, $n)),
            self::textFunction('len', static fn (array $values, mixed $text = null): int => TextOps::len($text)),
            self::textFunction('replace', static fn (array $values, mixed $text = null, mixed $search = null, mixed $replacement = null): string => TextOps::replace($text, $search, $replacement)),
            self::textFunction('alnum', static fn (array $values, mixed $text = null): string => TextOps::alnum($text)),
        ];
    }

    private static function textFunction(string $name, callable $evaluator): ExpressionFunction
    {
        return new ExpressionFunction(
            $name,
            static fn (): string => throw new \LogicException($name . '() is not compilable - evaluate() only.'),
            $evaluator,
        );
    }
}
