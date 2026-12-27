<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Exception\FieldNotAllowedException;
use Xplaya\Core\Access\Exception\FieldValueException;
use Xplaya\Core\Access\Exception\InvalidEnumValueException;
use Xplaya\Core\Access\Exception\InvalidFieldFormatException;
use Xplaya\Core\Access\Exception\InvalidFieldValueException;
use Xplaya\Core\Access\Exception\InvalidFieldPatternException;
use Xplaya\Core\Access\Exception\RequiredFieldMissingException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FileList;
use Xplaya\Core\Access\Exception\InvalidFileException;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\Meta\MatrixColumn;

/**
 * The camelCase/snake_case boundary, and the place the field mask is
 * actually applied to data.
 *
 * Pure translation - no database, no ACL decisions of its own. It is told
 * which fields are readable or editable and enforces exactly that, which
 * is what makes it testable on its own and keeps the interesting decisions
 * in one place (ScopeResolver/FieldSecurity) rather than smeared across
 * the mapping code.
 */
final class RowMapper
{
    /**
     * Raw database row -> API-shaped payload, keyed by logical name.
     *
     * A field the actor cannot read is ABSENT from the result, never
     * present as null: "you may not see this" and "this is empty" are
     * different facts and must not be confused by the consumer.
     *
     * @param array<string, mixed> $row Raw row keyed by column
     * @param array<int, string> $readableFields Logical names from FieldSecurity
     * @return array<string, mixed>
     */
    public function toPayload(EntityMeta $meta, array $row, array $readableFields): array
    {
        $readable = array_flip($readableFields);
        $payload = [];

        foreach ($meta->fields as $field) {
            // Allow-list rather than a chain of exclusions: a field is in
            // the payload only for a positive reason. Written as
            // "skip Internal, skip masked", a fourth visibility - Deprecated -
            // would have fallen through into the payload unnoticed, which is
            // exactly what happened while adding it.
            $included = match ($field->visibility) {
                FieldVisibility::System => true,
                FieldVisibility::Standard => isset($readable[$field->logicalName]),
                // Retired: the column and its data survive, nothing reads
                // them through the engine.
                FieldVisibility::Deprecated => false,
                // Never leaves the access layer, whatever the role says.
                FieldVisibility::Internal => false,
            };

            if (!$included) {
                continue;
            }

            if (!array_key_exists($field->column, $row)) {
                continue;
            }

            $payload[$field->logicalName] = $this->cast($field, $row[$field->column]);
        }

        return $payload;
    }

    /**
     * Incoming payload (logical names) -> columns, validating every key
     * against what this actor may edit. All or nothing: one field outside
     * the allowance rejects the whole operation rather than silently
     * dropping it, because a silent drop looks like success to the caller
     * and loses data.
     *
     * $enforceMissingRequired gobierna "Requerido" para un campo
     * que ni siquiera viene en $payload - DataAccess::create() lo pasa en
     * true (un alta debe dejar todo campo requerido resuelto), DataAccess::
     * update() lo deja en false (decir nada de un campo debe dejarlo
     * exactamente como estaba, mismo principio que resolveTeams()). Un
     * campo requerido que SÍ viene en el payload pero vacío se valida
     * siempre, en las dos operaciones - "vacío" y "ausente" son cosas
     * distintas y el primero es una intención explícita de vaciarlo.
     *
     * @param array<string, mixed> $payload
     * @param array<int, string> $editableFields Logical names from FieldSecurity
     * @param array<int, string> $hiddenFields Campos que una dependencia deja
     *        ocultos para este registro: si vienen en el payload se vacían
     *        (o se descartan si la columna no admite NULL), y quedan fuera de
     *        toda validación, incluido "Requerido" - un campo oculto nunca se exige.
     * @return array<string, mixed> Columns => values
     */
    public function toColumns(EntityMeta $meta, array $payload, array $editableFields, bool $enforceMissingRequired = false, array $hiddenFields = []): array
    {
        $editable = array_flip($editableFields);
        $hidden = array_flip($hiddenFields);
        $columns = [];

        foreach ($payload as $logicalName => $value) {
            $field = $meta->fieldByLogicalName((string) $logicalName);

            // Unknown, system-managed and internal fields are all refused
            // the same way: the client does not get to set them, and
            // saying which of the three it was would only help someone
            // enumerate the schema.
            if ($field === null || !$this->isSecurable($field)) {
                throw new FieldNotAllowedException($meta->name, (string) $logicalName);
            }

            if (!isset($editable[$field->logicalName])) {
                throw new FieldNotAllowedException($meta->name, $field->logicalName);
            }

            if (isset($hidden[$field->logicalName])) {
                if ($field->nullable) {
                    $columns[$field->column] = null;
                } elseif (in_array($field->type, [FieldType::String, FieldType::Text, FieldType::Enum], true)) {
                    $columns[$field->column] = '';
                }

                continue;
            }

            // Varios archivos: llega como texto separado por comas o como
            // lista, y se guarda siempre como texto (vacío es null).
            if ($field->type === FieldType::Files) {
                $ids = FileList::parse($value);
                if (count($ids) > FileList::MAX_FILES) {
                    $e = new InvalidFileException($field->logicalName, sprintf('admite hasta %d archivos.', FileList::MAX_FILES));
                    $e->entityType = $meta->name;

                    throw $e;
                }
                $value = FileList::encode($ids);
            }

            // Validaciones de FORMA (no de permiso) que este motor aplica a
            // un valor de escritura. Vacío/null nunca se valida en ninguna
            // de las dos - un Teléfono/Correo sigue siendo un String
            // opcional como cualquier otro, y un Enum sin ningún valor
            // todavía cargado en su catálogo se comporta como texto libre
            // (ver FieldDefinition::$enumOptions) - esto solo rechaza un
            // valor PRESENTE que no calza.
            try {
                if ($field->format !== null && $value !== null && $value !== '') {
                    $this->assertFormat($field, $value);
                }

                // B035: independiente de $format - un campo puede tener los
                // dos a la vez (Access\RowMapper::assertFormat() ya corrió
                // arriba si correspondía) o el patrón solo, sin ningún
                // $format. Mismo criterio de "vacío/null nunca se valida".
                if ($field->validationPattern !== null && $value !== null && $value !== '') {
                    $this->assertPattern($field, $value);
                }

                if ($value !== null && $value !== '') {
                    $value = $this->fitToType($field, $value);
                }

                if ($field->type === FieldType::Matrix) {
                    // Una matriz se valida contra sus columnas y se guarda como JSON.
                    $value = MatrixValue::encode(MatrixValue::normalize($field, $value));
                }

                if ($field->type === FieldType::Enum && $field->enumOptions !== [] && $value !== null && $value !== '') {
                    $this->assertEnumValue($field, $value);
                }
            } catch (FieldValueException $e) {
                $e->entityType = $meta->name;

                throw $e;
            }

            // "Requerido": un valor PRESENTE pero vacío en un
            // campo requerido se completa con requiredDefault, o se
            // rechaza si no hay respaldo configurado - nunca se valida
            // contra $format/$enumOptions (ver FieldDefinition::
            // $requiredDefault): es un respaldo de negocio, no un dato que
            // el cliente mandó.
            if ($field->required && ($value === null || $value === '')) {
                $value = $this->resolveRequiredValue($meta, $field);
            }

            // Una columna que no admite NULL no puede recibir un valor vacío
            // tal cual: un texto vacío se guarda como "" y cualquier otro
            // tipo se rechaza con un mensaje para el usuario, nunca con el
            // error de la base de datos.
            if (($value === null || $value === '') && !$field->nullable) {
                $value = $this->emptyValueForNotNull($meta, $field);
            }

            $columns[$field->column] = $value;
        }

        if ($enforceMissingRequired) {
            foreach ($meta->fields as $field) {
                if (!$field->required || !$this->isSecurable($field) || !isset($editable[$field->logicalName]) || isset($hidden[$field->logicalName])) {
                    continue;
                }

                // Ya se resolvió arriba, presente en el payload (vacío o
                // no) - esto solo cubre el campo AUSENTE por completo.
                if (array_key_exists($field->logicalName, $payload)) {
                    continue;
                }

                $columns[$field->column] = $this->resolveRequiredValue($meta, $field);
            }
        }

        return $columns;
    }

    /**
     * The value as its column can hold it, or a message for the person
     * instead of a database error (or a silent zero). A decimal written with
     * a comma ("12,5", "1.234,56") is accepted.
     */
    private function fitToType(FieldDefinition $field, mixed $value): mixed
    {
        $fail = static fn (string $problem) => new InvalidFieldValueException($field->logicalName, $problem);

        switch ($field->type) {
            case FieldType::Int:
                if (is_bool($value)) {
                    return (int) $value;
                }
                if (!is_int($value) && !(is_scalar($value) && preg_match('/^\s*-?\d+\s*$/', (string) $value) === 1)) {
                    throw $fail('debe ser un número entero.');
                }
                if (abs((float) $value) > 2147483647) {
                    throw $fail('está fuera del rango permitido.');
                }

                return $value;

            case FieldType::Decimal:
                if (is_string($value) && preg_match('/^\s*-?(\d{1,3}(\.\d{3})+|\d+),\d+\s*$/', $value) === 1) {
                    $value = str_replace(',', '.', str_replace('.', '', trim($value)));
                }
                if (!is_bool($value) && !is_numeric($value)) {
                    throw $fail('debe ser un número (por ejemplo 1234,5).');
                }
                if (abs((float) $value) >= 1.0e12) {
                    throw $fail('está fuera del rango permitido.');
                }

                return $value;

            case FieldType::Date:
            case FieldType::DateTime:
                $pattern = $field->type === FieldType::Date
                    ? '/^(\d{4})-(\d{2})-(\d{2})$/'
                    : '/^(\d{4})-(\d{2})-(\d{2})([ T]([01]\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?$/';
                if (!is_string($value) || preg_match($pattern, $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    throw $fail($field->type === FieldType::Date ? 'debe ser una fecha válida.' : 'debe ser una fecha y hora válida.');
                }

                return $value;

            case FieldType::Time:
                if (!is_string($value) || preg_match('/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d+)?)?$/', $value) !== 1) {
                    throw $fail('debe ser una hora válida.');
                }

                return $value;

            case FieldType::String:
                if (is_string($value) && mb_strlen($value) > 255) {
                    throw $fail('es demasiado largo (máximo 255 caracteres).');
                }

                return $value;

            case FieldType::Text:
                if (is_string($value) && strlen($value) > 65535) {
                    throw $fail('es demasiado largo.');
                }

                return $value;

            default:
                return $value;
        }
    }

    /**
     * El valor de respaldo de un campo "Requerido" sin dato - nunca NULL/''
     * en silencio: si el administrador no configuró requiredDefault, la
     * ausencia de dato se rechaza (RequiredFieldMissingException), igual
     * que el resto del motor rechaza en vez de improvisar (mismo criterio
     * que "A NOT NULL field needs an explicit default" en
     * Admin\SchemaSynchronizer::addField()).
     */
    private function emptyValueForNotNull(EntityMeta $meta, FieldDefinition $field): string
    {
        if (in_array($field->type, [FieldType::String, FieldType::Text, FieldType::Enum], true)) {
            return '';
        }

        throw new RequiredFieldMissingException($meta->name, $field->logicalName);
    }

    private function resolveRequiredValue(EntityMeta $meta, FieldDefinition $field): string
    {
        if ($field->requiredDefault !== null) {
            return $field->requiredDefault;
        }

        throw new RequiredFieldMissingException($meta->name, $field->logicalName);
    }

    /**
     * Logical name -> column for a filter or sort key. Separate from
     * toColumns() because reading a field and writing it are different
     * permissions, and because an unknown sort key is a caller bug rather
     * than a permission problem.
     */
    public function columnForReadableField(EntityMeta $meta, string $logicalName, array $readableFields): string
    {
        $field = $meta->fieldByLogicalName($logicalName);

        if ($field === null || $field->visibility === FieldVisibility::Internal) {
            throw new FieldNotAllowedException($meta->name, $logicalName);
        }

        if ($this->isSecurable($field) && !in_array($logicalName, $readableFields, true)) {
            // Filtering or sorting by a field you cannot read is a side
            // channel: the result set would tell you about its values.
            throw new FieldNotAllowedException($meta->name, $logicalName);
        }

        return $field->column;
    }

    /**
     * Only Standard fields are governed by role_permission_field. System
     * and Internal never were; Deprecated no longer is - a retired field
     * cannot be granted back by a role, it has to be un-deprecated first.
     */
    private function isSecurable(FieldDefinition $field): bool
    {
        return $field->visibility === FieldVisibility::Standard;
    }

    /**
     * Regex permisivo a propósito para "algo que parece un teléfono":
     * dígitos, espacios, guiones, paréntesis y un "+" inicial opcional, 6
     * a 20 caracteres - alcanza para rechazar un valor que claramente no
     * es un teléfono ("abc") sin imponer un formato regional (código de
     * país, cantidad exacta de dígitos) que esta instancia no pidió.
     * Compartido por FieldFormat::Phone y por LinkTemplate::Tel/Whatsapp
     * (B035) - un WhatsApp sigue siendo, en el fondo, un teléfono.
     */
    private const PHONE_PATTERN = '/^[+]?[0-9\s\-()]{6,20}$/';

    /**
     * FILTER_VALIDATE_EMAIL para Correo - la misma validación que PHP usa
     * en cualquier otro lado del ecosistema, sin reinventar un regex de
     * email (notoriamente fácil de hacer mal). Para Teléfono, self::
     * PHONE_PATTERN. Para un Link (B035), la validación depende de la
     * LinkTemplate elegida - Url exige FILTER_VALIDATE_URL con esquema
     * explícito (http://, https://, etc.: "google.com" sin esquema no
     * pasa, a propósito, es lo que hace falta para que el link `<a href>`
     * del detalle apunte a algún lado de verdad), Mailto se valida igual
     * que Correo, y Tel/Whatsapp igual que Teléfono. Un Link sin
     * plantilla (fila sembrada antes de B035) se trata como
     * LinkTemplate::Url, mismo comportamiento que ya tenía bajo el nombre
     * "Web".
     */
    /** "lat,lng" in decimal degrees: latitude -90..90, longitude -180..180. */
    private static function isCoordinates(string $value): bool
    {
        if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $value, $m) !== 1) {
            return false;
        }

        return abs((float) $m[1]) <= 90 && abs((float) $m[2]) <= 180;
    }

    private function assertFormat(FieldDefinition $field, mixed $value): void
    {
        $format = $field->format;
        if ($format === null) {
            return;
        }

        $valid = match ($format) {
            FieldFormat::Email => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            FieldFormat::Phone => is_string($value) && preg_match(self::PHONE_PATTERN, $value) === 1,
            FieldFormat::Location => is_string($value) && self::isCoordinates($value),
            FieldFormat::Autonumber => is_string($value) && mb_strlen($value) <= 100 && preg_match('/^[\\p{L}\\p{N}_.\\/-]+$/u', $value) === 1,
            FieldFormat::Link => match ($field->linkTemplate ?? LinkTemplate::Url) {
                LinkTemplate::Mailto => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                LinkTemplate::Tel, LinkTemplate::Whatsapp => is_string($value) && preg_match(self::PHONE_PATTERN, $value) === 1,
                LinkTemplate::Url => is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false,
            },
        };

        if (!$valid) {
            throw new InvalidFieldFormatException($field->logicalName, $format, $field->linkTemplate);
        }
    }

    /**
     * B035: la expresión regular libre de FieldDefinition::
     * $validationPattern, sin delimitadores en la base ('#' acá, elegido
     * porque un patrón de usuario casi nunca necesita escapar '#' - a
     * diferencia de '/', mucho más común en un patrón real). Ya se validó
     * que COMPILA en Admin\SchemaSynchronizer::addField() antes de
     * guardarse - acá solo se aplica. El modificador 'u' (UTF-8) cubre un
     * valor con tildes/ñ sin que el administrador tenga que acordarse de
     * pedirlo en su patrón.
     */
    private function assertPattern(FieldDefinition $field, mixed $value): void
    {
        if (!is_string($value) || @preg_match('#' . $field->validationPattern . '#u', $value) !== 1) {
            throw new InvalidFieldPatternException($field->logicalName);
        }
    }

    /**
     * Comparación exacta contra el catálogo activo (FieldDefinition::
     * $enumOptions, ya filtrado a valores no borrados por
     * FieldEnumValueGatewayInterface::findAllActive()) - sin normalizar
     * mayúsculas/espacios: el valor que se guarda es exactamente el que el
     * administrador definió al cargar el catálogo (B007).
     */
    private function assertEnumValue(FieldDefinition $field, mixed $value): void
    {
        if (!is_string($value)) {
            throw new InvalidEnumValueException($field->logicalName, (string) $value, $field->enumOptions);
        }

        foreach ($field->enumOptions as $option) {
            if ($option->value === $value) {
                return;
            }
        }

        throw new InvalidEnumValueException($field->logicalName, $value, $field->enumOptions);
    }

    private function cast(FieldDefinition $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($field->type) {
            FieldType::Bool => (bool) $value,
            FieldType::Int => (int) $value,
            FieldType::Matrix => MatrixValue::decode($value, array_map(static fn (MatrixColumn $c): string => $c->name, $field->effectiveMatrixColumns())),
            // Decimal stays a string on purpose: creditLimit is money, and
            // a float would quietly lose cents on the way out.
            default => $value,
        };
    }
}
