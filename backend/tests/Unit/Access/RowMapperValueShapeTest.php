<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Exception\InvalidFieldValueException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\RowMapper;

final class RowMapperValueShapeTest extends TestCase
{
    #[DataProvider('badValues')]
    public function test_a_value_that_does_not_fit_the_type_is_rejected(FieldType $type, mixed $value): void
    {
        $this->expectException(InvalidFieldValueException::class);

        $this->map($type, $value);
    }

    public static function badValues(): array
    {
        return [
            'text in an integer' => [FieldType::Int, 'abc'],
            'decimals in an integer' => [FieldType::Int, '2.5'],
            'integer out of range' => [FieldType::Int, '99999999999'],
            'text in a decimal' => [FieldType::Decimal, 'doce'],
            'decimal out of range' => [FieldType::Decimal, '99999999999999999999'],
            'date that does not exist' => [FieldType::Date, '2026-02-31'],
            'not a time' => [FieldType::Time, '25:00'],
            'not a date and time' => [FieldType::DateTime, 'mañana'],
            'text too long' => [FieldType::String, str_repeat('a', 256)],
        ];
    }

    #[DataProvider('goodValues')]
    public function test_a_value_that_fits_is_kept(FieldType $type, mixed $value, mixed $expected): void
    {
        self::assertSame($expected, $this->map($type, $value));
    }

    public static function goodValues(): array
    {
        return [
            'integer' => [FieldType::Int, '-7', '-7'],
            'decimal with a comma' => [FieldType::Decimal, '12,5', '12.5'],
            'decimal with thousands' => [FieldType::Decimal, '1.234,56', '1234.56'],
            'decimal with a point' => [FieldType::Decimal, '1234.5', '1234.5'],
            'date' => [FieldType::Date, '2026-12-31', '2026-12-31'],
            'date and time from a browser' => [FieldType::DateTime, '2026-12-31T23:59', '2026-12-31T23:59'],
            'time' => [FieldType::Time, '13:45', '13:45'],
        ];
    }

    private function map(FieldType $type, mixed $value): mixed
    {
        $meta = new EntityMeta('Thing', 'thing', false, false, [
            new FieldDefinition('value', 'value', $type, FieldVisibility::Standard),
        ], [], new Layout([], []));

        return (new RowMapper())->toColumns($meta, ['value' => $value], ['value'])['value'];
    }
}
