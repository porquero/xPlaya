<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * One column of a matrix field: the name a row uses as key (camelCase, like a
 * logical field name), the label people read, and what it holds.
 *
 * @api
 */
final class MatrixColumn
{
    public const MAX_COLUMNS = 8;

    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly MatrixColumnType $type = MatrixColumnType::Text,
    ) {
    }

    /** Columns an action matrix always has, ahead of any extra ones. */
    public const ACTION_CODE = 'code';
    public const ACTION_LABEL = 'label';
    public const ACTION_SELECTED = 'selected';

    /** Optional extra column of an action matrix: the button's color, as '#RRGGBB'. */
    public const ACTION_COLOR = 'color';

    /**
     * Implicit column of every action matrix, never declared by hand: who may
     * answer this button (see ActionAudience).
     */
    public const ACTION_WHO = 'who';

    /** Optional extra column of an action matrix: the question shown above the buttons (the first one found is used). */
    public const ACTION_TITLE = 'title';
    public const ACTION_TITLE_MAX = 200;

    /**
     * The extra columns every action field made by Setup IA carries: the
     * color and the title of the buttons, added when not already declared.
     *
     * @param list<self> $extras
     * @return list<self>
     */
    public static function withActionDefaults(array $extras): array
    {
        $have = array_map(static fn (self $c): string => $c->name, $extras);
        foreach ([[self::ACTION_COLOR, 'Color'], [self::ACTION_TITLE, 'Título']] as [$name, $label]) {
            if (!in_array($name, $have, true)) {
                $extras[] = new self($name, $label);
            }
        }

        return $extras;
    }

    /**
     * The columns of a matrix field as the engine reads and writes them: the
     * declared ones, plus the implicit audience column of an action matrix.
     *
     * @param list<self> $declared
     * @return list<self>
     */
    public static function effective(array $declared, bool $matrixActions): array
    {
        if (!$matrixActions) {
            return $declared;
        }
        foreach ($declared as $column) {
            if ($column->name === self::ACTION_WHO) {
                return $declared;
            }
        }

        return [...$declared, new self(self::ACTION_WHO, 'Quién responde')];
    }

    /** @return list<self> */
    public static function actionBase(): array
    {
        return [
            new self(self::ACTION_CODE, 'Código'),
            new self(self::ACTION_LABEL, 'Etiqueta'),
            new self(self::ACTION_SELECTED, 'Elegida', MatrixColumnType::Bool),
        ];
    }

    /**
     * Reads the columns as an administrator types them: one per line,
     * `name,Label,type` (the label and the type are optional; the type is
     * text, number or boolean; the old Spanish names are still read).
     *
     * @return list<self>
     * @throws \InvalidArgumentException With a message for the person who typed it.
     */
    public static function parseLines(string $text): array
    {
        $columns = [];
        $seen = [];
        foreach (preg_split('/\R/', $text) ?: [] as $number => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode(',', $line));
            $name = $parts[0];
            if (preg_match('/^[a-z][A-Za-z0-9]*$/', $name) !== 1) {
                throw new \InvalidArgumentException(sprintf('Columna %d: el nombre «%s» debe empezar con minúscula y usar solo letras y números.', $number + 1, $name));
            }
            if (isset($seen[$name])) {
                throw new \InvalidArgumentException(sprintf('Columna %d: el nombre «%s» está repetido.', $number + 1, $name));
            }
            $seen[$name] = true;

            $type = self::typeFrom($parts[2] ?? '');
            if ($type === null) {
                throw new \InvalidArgumentException(sprintf('Columna %d: el tipo «%s» no existe (usa text, number o boolean).', $number + 1, $parts[2]));
            }
            $columns[] = new self($name, ($parts[1] ?? '') !== '' ? $parts[1] : $name, $type);
        }

        if ($columns === []) {
            throw new \InvalidArgumentException('Columnas: agrega al menos una.');
        }
        if (count($columns) > self::MAX_COLUMNS) {
            throw new \InvalidArgumentException(sprintf('Columnas: máximo %d.', self::MAX_COLUMNS));
        }

        return $columns;
    }

    /** @param list<self> $columns */
    public static function toLines(array $columns): string
    {
        return implode("\n", array_map(static fn (self $c): string => $c->name . ',' . $c->label . ',' . $c->type->keyword(), $columns));
    }

    /**
     * @param list<self> $columns
     * @return list<array{name: string, label: string, type: string}>
     */
    public static function toStored(array $columns): array
    {
        return array_map(static fn (self $c): array => ['name' => $c->name, 'label' => $c->label, 'type' => $c->type->value], $columns);
    }

    /**
     * @param mixed $stored What toStored() produced, as JSON text or already decoded.
     * @return list<self>
     */
    public static function fromStored(mixed $stored): array
    {
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }

        $columns = [];
        foreach (is_array($stored) ? $stored : [] as $item) {
            if (!is_array($item) || !isset($item['name'])) {
                continue;
            }
            $columns[] = new self((string) $item['name'], (string) ($item['label'] ?? $item['name']), MatrixColumnType::tryFrom((string) ($item['type'] ?? '')) ?? MatrixColumnType::Text);
        }

        return $columns;
    }

    private static function typeFrom(string $text): ?MatrixColumnType
    {
        return match (mb_strtolower($text)) {
            '', 'text', 'texto' => MatrixColumnType::Text,
            'number', 'numero', 'número', 'num' => MatrixColumnType::Number,
            'boolean', 'bool', 'booleano', 'si/no', 'sí/no', 'sino' => MatrixColumnType::Bool,
            default => null,
        };
    }
}
