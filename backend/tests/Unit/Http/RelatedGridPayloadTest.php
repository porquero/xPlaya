<?php

declare(strict_types=1);

namespace App\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Http\RelatedGridPayload;

final class RelatedGridPayloadTest extends TestCase
{
    private function meta(): EntityMeta
    {
        return new EntityMeta(
            name: 'Linea',
            table: 'linea',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                new FieldDefinition('detalle', 'detalle', FieldType::String),
                new FieldDefinition('cantidad', 'cantidad', FieldType::Int),
                new FieldDefinition('activa', 'activa', FieldType::Bool),
                new FieldDefinition('mes', 'mes', FieldType::Date, datePrecision: DatePrecision::MonthYear),
                new FieldDefinition('interno', 'interno', FieldType::String, FieldVisibility::Internal),
            ],
            relations: [],
            layout: new Layout(listFields: ['detalle'], detailFields: ['detalle']),
        );
    }

    public function test_converts_each_cell_like_the_record_form_and_only_for_editable_fields(): void
    {
        $data = RelatedGridPayload::fromInput(
            $this->meta(),
            ['detalle' => '', 'cantidad' => '5', 'activa' => '0', 'mes' => '2026-08', 'interno' => 'x', 'cualquiera' => 'y'],
            ['detalle', 'cantidad', 'activa', 'mes', 'interno'],
        );

        self::assertSame(['detalle' => null, 'cantidad' => 5, 'activa' => false, 'mes' => '2026-08-01'], $data);
    }

    public function test_a_field_the_actor_cannot_edit_is_ignored_even_if_sent(): void
    {
        $data = RelatedGridPayload::fromInput($this->meta(), ['detalle' => 'a', 'cantidad' => '5'], ['detalle']);

        self::assertSame(['detalle' => 'a'], $data);
    }

    public function test_only_what_changed_is_kept(): void
    {
        $changes = RelatedGridPayload::onlyChanges(
            ['detalle' => 'a', 'cantidad' => 5, 'activa' => true],
            ['detalle' => 'a', 'cantidad' => '4', 'activa' => 1, 'otro' => 'z'],
        );

        self::assertSame(['cantidad' => 5], $changes);
    }

    public function test_a_decimal_written_with_trailing_zeros_is_not_a_change(): void
    {
        self::assertSame([], RelatedGridPayload::onlyChanges(['precio' => '10'], ['precio' => '10.00']));
    }
}
