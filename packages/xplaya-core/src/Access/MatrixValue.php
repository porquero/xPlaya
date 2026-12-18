<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Exception\InvalidMatrixValueException;
use Xplaya\Core\Access\Meta\EnumColor;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Access\Meta\MatrixColumnType;

/**
 * The value of a matrix field: a list of rows, each a map from column name to
 * a scalar. In the engine it is always a PHP array; in the database it is
 * JSON. This is the only place that converts between the two and the only
 * place that decides what a valid matrix is.
 */
final class MatrixValue
{
    public const MAX_ROWS = 50;

    /**
     * What a stored column holds, as rows. Anything that is not a valid list
     * of rows (an empty column, a damaged value) reads as no rows.
     *
     * @param ?list<string> $columns Names of the field's current columns; null keeps every key
     * @return list<array<string, mixed>>
     */
    public static function decode(mixed $stored, ?array $columns = null): array
    {
        if (is_string($stored) && $stored !== '') {
            $stored = json_decode($stored, true);
        }
        $rows = is_array($stored) ? array_values(array_filter($stored, 'is_array')) : [];

        if ($columns !== null) {
            // A column that was deleted from the field keeps its old values in
            // stored rows; they are left out of what the engine reads.
            $keep = array_flip($columns);
            $rows = array_map(static fn (array $row): array => array_intersect_key($row, $keep), $rows);
        }

        return $rows;
    }

    /**
     * Checks what was written against the field's columns and returns the
     * rows in their final shape: every declared column present (null when
     * empty), nothing else, numbers as numbers, yes/no as booleans.
     *
     * @return list<array<string, mixed>>
     * @throws InvalidMatrixValueException
     */
    public static function normalize(FieldDefinition $field, mixed $value): array
    {
        if ($value === null) {
            // Dejar la matriz vacía (por ejemplo, para volver a ofrecer los botones).
            $value = [];
        }
        if (is_string($value) && $field->matrixActions && trim($value) !== '' && !in_array($value[0], ['[', '{'], true)) {
            // "aprobar,rechazar": a list of action codes, as a rule offers them.
            $value = array_map(
                static fn (string $code): array => [MatrixColumn::ACTION_CODE => $code, MatrixColumn::ACTION_LABEL => mb_convert_case(str_replace('_', ' ', $code), MB_CASE_TITLE)],
                array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $c): bool => $c !== '')),
            );
        }
        if (is_string($value)) {
            $value = trim($value) === '' ? [] : json_decode($value, true);
        }
        if (is_array($value) && $field->matrixActions) {
            $value = array_map(
                static fn (mixed $row): mixed => is_string($row) ? [MatrixColumn::ACTION_CODE => $row, MatrixColumn::ACTION_LABEL => mb_convert_case(str_replace('_', ' ', $row), MB_CASE_TITLE)] : $row,
                $value,
            );
        }
        if (!is_array($value) || ($value !== [] && !array_is_list($value))) {
            throw new InvalidMatrixValueException($field->logicalName, 'debe ser una lista de filas.');
        }
        if (count($value) > self::MAX_ROWS) {
            throw new InvalidMatrixValueException($field->logicalName, sprintf('admite hasta %d filas.', self::MAX_ROWS));
        }

        $columns = [];
        foreach ($field->effectiveMatrixColumns() as $column) {
            $columns[$column->name] = $column;
        }

        $rows = [];
        foreach ($value as $position => $row) {
            if (!is_array($row)) {
                throw new InvalidMatrixValueException($field->logicalName, sprintf('la fila %d no es válida.', $position + 1));
            }
            foreach (array_keys($row) as $key) {
                if (!isset($columns[$key])) {
                    throw new InvalidMatrixValueException($field->logicalName, sprintf('la fila %d trae la columna «%s», que no existe.', $position + 1, (string) $key));
                }
            }

            $clean = [];
            foreach ($columns as $name => $column) {
                $clean[$name] = self::cell($field, $position + 1, $column->label, $column->type, $row[$name] ?? null);
                if ($field->matrixActions && $name === MatrixColumn::ACTION_COLOR && $clean[$name] !== null && $clean[$name] !== '') {
                    try {
                        $clean[$name] = EnumColor::normalize((string) $clean[$name]);
                    } catch (\InvalidArgumentException) {
                        throw new InvalidMatrixValueException($field->logicalName, sprintf('la fila %d: «%s» debe ser un color hexadecimal, p. ej. #1a73e8.', $position + 1, $column->label));
                    }
                }
            }
            $title = $field->matrixActions ? ($clean[MatrixColumn::ACTION_TITLE] ?? null) : null;
            if (is_string($title) && mb_strlen($title) > MatrixColumn::ACTION_TITLE_MAX) {
                throw new InvalidMatrixValueException($field->logicalName, sprintf('la fila %d: el título no puede superar %d caracteres.', $position + 1, MatrixColumn::ACTION_TITLE_MAX));
            }
            if (array_filter($clean, static fn (mixed $v): bool => $v !== null && $v !== '' && $v !== false) !== []) {
                $rows[] = $clean;
            }
        }

        if ($field->matrixActions) {
            self::assertActionRows($field, $rows);
        }

        return $rows;
    }

    /** The code of the chosen action of an action matrix, or null while none is chosen. */
    public static function selectedCode(array $rows): ?string
    {
        foreach ($rows as $row) {
            if (($row[MatrixColumn::ACTION_SELECTED] ?? false) === true) {
                return (string) ($row[MatrixColumn::ACTION_CODE] ?? '');
            }
        }

        return null;
    }

    /**
     * The same rows with the action `$code` chosen, or null when no row has that code.
     *
     * @param list<array<string, mixed>> $rows
     * @return ?list<array<string, mixed>>
     */
    public static function withSelected(array $rows, string $code): ?array
    {
        $found = false;
        foreach ($rows as $i => $row) {
            $isIt = ($row[MatrixColumn::ACTION_CODE] ?? null) === $code;
            $found = $found || $isIt;
            $rows[$i][MatrixColumn::ACTION_SELECTED] = $isIt;
        }

        return $found ? $rows : null;
    }

    /** @param list<array<string, mixed>> $rows */
    private static function assertActionRows(FieldDefinition $field, array $rows): void
    {
        $codes = [];
        $selected = 0;
        foreach ($rows as $position => $row) {
            $code = (string) ($row[MatrixColumn::ACTION_CODE] ?? '');
            if ($code === '' || ($row[MatrixColumn::ACTION_LABEL] ?? '') === '') {
                throw new InvalidMatrixValueException($field->logicalName, sprintf('la fila %d necesita código y etiqueta.', $position + 1));
            }
            if (isset($codes[$code])) {
                throw new InvalidMatrixValueException($field->logicalName, sprintf('el código «%s» está repetido.', $code));
            }
            $codes[$code] = true;
            $selected += ($row[MatrixColumn::ACTION_SELECTED] ?? false) === true ? 1 : 0;
        }
        if ($selected > 1) {
            throw new InvalidMatrixValueException($field->logicalName, 'solo una acción puede estar elegida.');
        }
    }

    /** The JSON a column stores; null when there are no rows. */
    public static function encode(array $rows): ?string
    {
        return $rows === [] ? null : json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function cell(FieldDefinition $field, int $row, string $label, MatrixColumnType $type, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $type === MatrixColumnType::Bool ? false : null;
        }

        switch ($type) {
            case MatrixColumnType::Number:
                if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
                    throw new InvalidMatrixValueException($field->logicalName, sprintf('la fila %d: «%s» debe ser un número.', $row, $label));
                }

                return $value + 0;
            case MatrixColumnType::Bool:
                if (is_bool($value)) {
                    return $value;
                }
                if (in_array($value, [1, '1', 'true', 'on'], true)) {
                    return true;
                }
                if (in_array($value, [0, '0', 'false', 'off'], true)) {
                    return false;
                }
                throw new InvalidMatrixValueException($field->logicalName, sprintf('la fila %d: «%s» debe ser sí o no.', $row, $label));
            default:
                if (!is_scalar($value)) {
                    throw new InvalidMatrixValueException($field->logicalName, sprintf('la fila %d: «%s» debe ser texto.', $row, $label));
                }
                $text = (string) $value;
                if (mb_strlen($text) > 500) {
                    throw new InvalidMatrixValueException($field->logicalName, sprintf('la fila %d: «%s» admite hasta 500 caracteres.', $row, $label));
                }

                return $text;
        }
    }
}
