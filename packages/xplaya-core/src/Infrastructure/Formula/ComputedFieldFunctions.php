<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Formula;

use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;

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
        ];
    }

    /** Longest text substr()/replace() will return; a badly written formula cannot grow memory without limit. */
    private const MAX_RESULT_LENGTH = 10000;

    /**
     * Pure text functions. An empty or null input, or an invalid number,
     * always gives '' - an optional field with no value is the normal state of
     * a new record and a formula must not blow up over it.
     *
     * @return list<ExpressionFunction>
     */
    private function textFunctions(): array
    {
        $transliterate = self::transliterator();

        return [
            self::textFunction('left', static function (array $values, mixed $text = null, mixed $n = null): string {
                $text = self::text($text);
                $n = self::count($n);

                return $text === '' || $n === null ? '' : mb_substr($text, 0, min($n, self::MAX_RESULT_LENGTH));
            }),
            self::textFunction('substr', static function (array $values, mixed $text = null, mixed $start = null, mixed $length = null): string {
                $text = self::text($text);
                $start = self::count($start);
                $length = self::count($length);

                return $text === '' || $start === null || $length === null
                    ? ''
                    : mb_substr($text, $start, min($length, self::MAX_RESULT_LENGTH));
            }),
            self::textFunction('word', static function (array $values, mixed $text = null, mixed $n = null): string {
                $text = self::text($text);
                $n = self::count($n);
                if ($text === '' || $n === null || $n < 1) {
                    return '';
                }
                $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);

                return $words === false ? '' : ($words[$n - 1] ?? '');
            }),
            self::textFunction('len', static fn (array $values, mixed $text = null): int => mb_strlen(self::text($text))),
            self::textFunction('replace', static function (array $values, mixed $text = null, mixed $search = null, mixed $replacement = null): string {
                $text = self::text($text);
                $search = self::text($search);
                if ($text === '' || $search === '') {
                    return $text;
                }
                $result = str_replace($search, self::text($replacement), $text);

                return mb_strlen($result) > self::MAX_RESULT_LENGTH ? mb_substr($result, 0, self::MAX_RESULT_LENGTH) : $result;
            }),
            self::textFunction('alnum', static function (array $values, mixed $text = null) use ($transliterate): string {
                $text = self::text($text);
                if ($text === '') {
                    return '';
                }

                return preg_replace('/[^A-Za-z0-9]+/', '', $transliterate($text)) ?? '';
            }),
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

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** A non-negative whole number, or null when the argument is anything else. */
    private static function count(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_float($value) && $value >= 0 && $value === floor($value)) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Accent stripper for alnum(). Fails when the server has neither the intl
     * transliterator nor iconv: returning text that still has accents would
     * silently produce wrong codes.
     *
     * @return \Closure(string): string
     */
    private static function transliterator(): \Closure
    {
        if (function_exists('transliterator_transliterate')) {
            return static fn (string $text): string => transliterator_transliterate('Any-Latin; Latin-ASCII', $text) ?: '';
        }
        if (function_exists('iconv')) {
            return static fn (string $text): string => (string) @iconv('UTF-8', 'ASCII//TRANSLIT', $text);
        }

        throw new \RuntimeException('The alnum() formula function needs the PHP intl extension or iconv to remove accents; enable one of them on this server.');
    }
}
