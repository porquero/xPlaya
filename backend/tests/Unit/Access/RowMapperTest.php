<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Exception\InvalidFieldFormatException;
use Xplaya\Core\Access\Exception\InvalidFieldPatternException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\RowMapper;

/**
 * PHP puro, sin base: RowMapper no hace I/O propio (mismo criterio que
 * EntityFormFieldsTest para Http\EntityFormFields) - un EntityMeta armado a
 * mano con un solo campo bajo prueba alcanza para ejercitar
 * assertFormat()/assertPattern() a través de toColumns(), que es la única
 * puerta de entrada pública a las dos (ambas son privadas a propósito).
 *
 * B035: cubre las cuatro LinkTemplate (antes esto no existía - Link/Url era
 * el único caso y no tenía test propio) y el nuevo eje $validationPattern,
 * incluyendo que los dos puedan combinarse en el mismo campo y que
 * "vacío/null nunca se valida" siga valiendo para el patrón igual que ya
 * valía para $format.
 */
final class RowMapperTest extends TestCase
{
    public function test_link_field_with_url_template_accepts_a_url_with_scheme(): void
    {
        $columns = $this->mapper()->toColumns(
            $this->metaWithField($this->linkField(LinkTemplate::Url)),
            ['site' => 'https://example.com'],
            ['site'],
        );

        self::assertSame('https://example.com', $columns['site']);
    }

    public function test_link_field_with_url_template_rejects_a_value_without_a_scheme(): void
    {
        $this->expectException(InvalidFieldFormatException::class);

        $this->mapper()->toColumns(
            $this->metaWithField($this->linkField(LinkTemplate::Url)),
            ['site' => 'example.com'],
            ['site'],
        );
    }

    public function test_a_rejected_value_names_the_entity_so_the_message_can_use_the_fields_label(): void
    {
        $meta = $this->metaWithField($this->linkField(LinkTemplate::Url));

        try {
            $this->mapper()->toColumns($meta, ['site' => 'example.com'], ['site']);
            self::fail('the value must be rejected');
        } catch (InvalidFieldFormatException $e) {
            self::assertSame($meta->name, $e->entityType);
            self::assertSame('site', $e->field);
            self::assertStringContainsString("'Sitio web'", $e->messageFor('Sitio web'));
            self::assertStringNotContainsString("'site'", $e->messageFor('Sitio web'));
        }
    }

    public function test_link_field_with_mailto_template_accepts_a_valid_email(): void
    {
        $columns = $this->mapper()->toColumns(
            $this->metaWithField($this->linkField(LinkTemplate::Mailto)),
            ['site' => 'ventas@example.com'],
            ['site'],
        );

        self::assertSame('ventas@example.com', $columns['site']);
    }

    public function test_link_field_with_mailto_template_rejects_an_invalid_email(): void
    {
        $this->expectException(InvalidFieldFormatException::class);

        $this->mapper()->toColumns(
            $this->metaWithField($this->linkField(LinkTemplate::Mailto)),
            ['site' => 'no-es-un-correo'],
            ['site'],
        );
    }

    public function test_link_field_with_tel_template_accepts_a_phone_like_value(): void
    {
        $columns = $this->mapper()->toColumns(
            $this->metaWithField($this->linkField(LinkTemplate::Tel)),
            ['site' => '+54 11 4444-5555'],
            ['site'],
        );

        self::assertSame('+54 11 4444-5555', $columns['site']);
    }

    public function test_link_field_with_tel_template_rejects_a_value_that_is_not_phone_like(): void
    {
        $this->expectException(InvalidFieldFormatException::class);

        $this->mapper()->toColumns(
            $this->metaWithField($this->linkField(LinkTemplate::Tel)),
            ['site' => 'abc'],
            ['site'],
        );
    }

    public function test_link_field_with_whatsapp_template_accepts_a_phone_like_value(): void
    {
        // Whatsapp valida exactamente igual que Tel (ver RowMapper::
        // assertFormat()) - el propio wa.me/ se arma en el detalle
        // (entity/detail.html.twig), no acá.
        $columns = $this->mapper()->toColumns(
            $this->metaWithField($this->linkField(LinkTemplate::Whatsapp)),
            ['site' => '+5491144445555'],
            ['site'],
        );

        self::assertSame('+5491144445555', $columns['site']);
    }

    public function test_link_field_with_whatsapp_template_rejects_a_value_that_is_not_phone_like(): void
    {
        $this->expectException(InvalidFieldFormatException::class);

        $this->mapper()->toColumns(
            $this->metaWithField($this->linkField(LinkTemplate::Whatsapp)),
            ['site' => 'no es un telefono'],
            ['site'],
        );
    }

    public function test_a_link_field_without_a_template_falls_back_to_url_validation(): void
    {
        // Una fila Link (antes "Web") sembrada antes de B035, sin
        // linkTemplate todavía - RowMapper la trata como LinkTemplate::Url,
        // el mismo comportamiento que ya tenía.
        $this->expectException(InvalidFieldFormatException::class);

        $this->mapper()->toColumns(
            $this->metaWithField(new FieldDefinition(
                'site',
                'site',
                FieldType::String,
                FieldVisibility::Standard,
                format: FieldFormat::Link,
            )),
            ['site' => 'no-tiene-esquema'],
            ['site'],
        );
    }

    public function test_validation_pattern_accepts_a_matching_value(): void
    {
        $columns = $this->mapper()->toColumns(
            $this->metaWithField($this->patternField('^[A-Z]{2}\d{6}$')),
            ['code' => 'AB123456'],
            ['code'],
        );

        self::assertSame('AB123456', $columns['code']);
    }

    public function test_validation_pattern_rejects_a_non_matching_value(): void
    {
        $this->expectException(InvalidFieldPatternException::class);

        $this->mapper()->toColumns(
            $this->metaWithField($this->patternField('^[A-Z]{2}\d{6}$')),
            ['code' => 'ab123'],
            ['code'],
        );
    }

    public function test_validation_pattern_is_skipped_for_a_null_or_empty_value(): void
    {
        // "vacío/null nunca se valida" (mismo criterio que assertFormat()) -
        // un campo con patrón sigue siendo opcional como cualquier otro.
        $mapper = $this->mapper();
        $meta = $this->metaWithField($this->patternField('^[A-Z]{2}\d{6}$'));

        self::assertSame(['code' => null], $mapper->toColumns($meta, ['code' => null], ['code']));
        self::assertSame(['code' => ''], $mapper->toColumns($meta, ['code' => ''], ['code']));
    }

    public function test_format_and_pattern_can_combine_on_the_same_field(): void
    {
        // B035: los dos ejes son ortogonales - un correo que además debe
        // pertenecer a un dominio puntual, por ejemplo.
        $field = new FieldDefinition(
            'workEmail',
            'work_email',
            FieldType::String,
            FieldVisibility::Standard,
            format: FieldFormat::Email,
            validationPattern: '@example\.com$',
        );
        $meta = $this->metaWithField($field);
        $mapper = $this->mapper();

        self::assertSame(
            ['work_email' => 'ana@example.com'],
            $mapper->toColumns($meta, ['workEmail' => 'ana@example.com'], ['workEmail']),
        );

        $this->expectException(InvalidFieldPatternException::class);
        $mapper->toColumns($meta, ['workEmail' => 'ana@otrodominio.com'], ['workEmail']);
    }

    public function test_a_pattern_field_without_any_format_is_validated_by_the_pattern_alone(): void
    {
        // La forma genérica de "validar el formato de ingreso" para
        // cualquier campo de texto sin un $format ya canjeado.
        $this->expectException(InvalidFieldPatternException::class);

        $this->mapper()->toColumns(
            $this->metaWithField($this->patternField('^\d+$')),
            ['code' => 'no-son-solo-digitos'],
            ['code'],
        );
    }

    /** @return iterable<string, array{string, bool}> */
    public static function locations(): iterable
    {
        yield 'santiago' => ['-33.4489,-70.6693', true];
        yield 'con espacios' => [' -33.4489 , -70.6693 ', true];
        yield 'enteros' => ['10,20', true];
        yield 'latitud fuera de rango' => ['91,10', false];
        yield 'longitud fuera de rango' => ['10,181', false];
        yield 'un solo número' => ['-33.4489', false];
        yield 'texto' => ['aquí', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('locations')]
    public function test_a_location_field_needs_latitude_and_longitude_in_range(string $value, bool $valid): void
    {
        $field = new FieldDefinition('spot', 'spot', FieldType::String, FieldVisibility::Standard, format: FieldFormat::Location);
        if (!$valid) {
            $this->expectException(InvalidFieldFormatException::class);
        }

        $columns = $this->mapper()->toColumns($this->metaWithField($field), ['spot' => $value], ['spot']);

        self::assertSame($value, $columns['spot']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function folios(): iterable
    {
        yield 'solo numero' => ['002166', true];
        yield 'con prefijo' => ['OC-000097', true];
        yield 'con barra' => ['2026/0042', true];
        yield 'con espacio' => ['OC 97', false];
        yield 'con simbolo' => ['OC#97', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('folios')]
    public function test_an_autonumber_value_brought_with_the_record_must_look_like_a_folio(string $value, bool $valid): void
    {
        $field = new FieldDefinition('folio', 'folio', FieldType::String, FieldVisibility::Standard, format: FieldFormat::Autonumber);
        if (!$valid) {
            $this->expectException(InvalidFieldFormatException::class);
        }

        $columns = $this->mapper()->toColumns($this->metaWithField($field), ['folio' => $value], ['folio']);

        self::assertSame($value, $columns['folio']);
    }

    private function linkField(LinkTemplate $template): FieldDefinition
    {
        return new FieldDefinition(
            'site',
            'site',
            FieldType::String,
            FieldVisibility::Standard,
            format: FieldFormat::Link,
            linkTemplate: $template,
        );
    }

    private function patternField(string $pattern): FieldDefinition
    {
        return new FieldDefinition(
            'code',
            'code',
            FieldType::String,
            FieldVisibility::Standard,
            validationPattern: $pattern,
        );
    }

    public function test_a_hidden_field_in_the_payload_is_emptied_and_never_validated_or_required(): void
    {
        $field = new FieldDefinition('code', 'code', FieldType::String, required: true, validationPattern: '^[A-Z]{2}$');

        $columns = $this->mapper()->toColumns(
            $this->metaWithField($field),
            ['code' => 'no-valido'],
            ['code'],
            hiddenFields: ['code'],
        );

        self::assertSame(['code' => null], $columns);
    }

    public function test_a_hidden_required_field_absent_from_the_payload_is_not_demanded_on_create(): void
    {
        $field = new FieldDefinition('code', 'code', FieldType::String, required: true);

        $columns = $this->mapper()->toColumns(
            $this->metaWithField($field),
            [],
            ['code'],
            enforceMissingRequired: true,
            hiddenFields: ['code'],
        );

        self::assertSame([], $columns);
    }

    public function test_a_hidden_field_whose_column_is_not_nullable_is_emptied_to_empty_text(): void
    {
        $field = new FieldDefinition('code', 'code', FieldType::String, nullable: false);

        $columns = $this->mapper()->toColumns(
            $this->metaWithField($field),
            ['code' => 'x'],
            ['code'],
            hiddenFields: ['code'],
        );

        self::assertSame(['code' => ''], $columns);
    }

    public function test_an_empty_text_on_a_not_null_column_that_is_not_required_is_stored_as_empty_text(): void
    {
        $field = new FieldDefinition('name', 'name', FieldType::String, nullable: false);

        foreach ([null, ''] as $empty) {
            $columns = $this->mapper()->toColumns($this->metaWithField($field), ['name' => $empty], ['name']);

            self::assertSame(['name' => ''], $columns);
        }
    }

    public function test_an_empty_value_on_a_required_not_null_column_still_asks_the_user_for_it(): void
    {
        $field = new FieldDefinition('name', 'name', FieldType::String, nullable: false, required: true);

        $this->expectException(\Xplaya\Core\Access\Exception\RequiredFieldMissingException::class);

        $this->mapper()->toColumns($this->metaWithField($field), ['name' => ''], ['name']);
    }

    public function test_an_empty_non_text_value_on_a_not_null_column_is_a_user_message_not_a_database_error(): void
    {
        $field = new FieldDefinition('quantity', 'quantity', FieldType::Int, nullable: false);

        $this->expectException(\Xplaya\Core\Access\Exception\RequiredFieldMissingException::class);

        $this->mapper()->toColumns($this->metaWithField($field), ['quantity' => null], ['quantity']);
    }

    private function metaWithField(FieldDefinition $field): EntityMeta
    {
        return new EntityMeta(
            name: 'Widget',
            table: 'widget',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                $field,
            ],
            relations: [],
            layout: new Layout(
                listFields: ['id'],
                detailFields: [$field->logicalName],
            ),
        );
    }

    private function mapper(): RowMapper
    {
        return new RowMapper();
    }
}
