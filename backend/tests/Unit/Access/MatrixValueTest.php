<?php

declare(strict_types=1);

namespace Xplaya\Backend\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Exception\InvalidMatrixValueException;
use Xplaya\Core\Access\MatrixValue;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\MatrixColumn;

final class MatrixValueTest extends TestCase
{
    private function field(): FieldDefinition
    {
        return new FieldDefinition(
            'charges', 'charges', FieldType::Matrix, FieldVisibility::Standard,
            matrixColumns: MatrixColumn::parseLines("concept,Concepto,texto\namount,Monto,número\npaid,Pagado,sí/no"),
        );
    }

    public function test_it_parses_the_columns_an_administrator_types(): void
    {
        $columns = MatrixColumn::parseLines("concept,Concepto\namount,Monto,numero");

        self::assertSame(['concept', 'amount'], array_map(static fn (MatrixColumn $c) => $c->name, $columns));
        self::assertSame('number', $columns[1]->type->value);
        self::assertEquals($columns, MatrixColumn::fromStored(MatrixColumn::toStored($columns)));
    }

    public function test_an_action_matrix_accepts_a_hex_color_column_and_rejects_anything_else(): void
    {
        $field = new FieldDefinition(
            'actions', 'actions', FieldType::Matrix, FieldVisibility::Standard,
            matrixColumns: [...MatrixColumn::actionBase(), ...MatrixColumn::parseLines('color,Color')],
            matrixActions: true,
        );

        $rows = MatrixValue::normalize($field, [['code' => 'approve', 'label' => 'Approve', 'color' => '#2FB344']]);
        self::assertSame('#2fb344', $rows[0]['color']);

        $this->expectException(InvalidMatrixValueException::class);
        MatrixValue::normalize($field, [['code' => 'reject', 'label' => 'Reject', 'color' => 'rojo']]);
    }

    public function test_it_rejects_repeated_or_malformed_column_names(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MatrixColumn::parseLines("a,A\na,B");
    }

    public function test_it_normalizes_rows_and_round_trips_through_json(): void
    {
        $rows = MatrixValue::normalize($this->field(), [
            ['concept' => 'Envío', 'amount' => '1500.5', 'paid' => '1'],
            ['concept' => 'Seguro'],
        ]);

        self::assertSame(1500.5, $rows[0]['amount']);
        self::assertTrue($rows[0]['paid']);
        self::assertNull($rows[1]['amount']);
        self::assertFalse($rows[1]['paid']);
        self::assertSame($rows, MatrixValue::decode(MatrixValue::encode($rows)));
    }

    public function test_blank_rows_are_dropped_and_no_rows_store_null(): void
    {
        $rows = MatrixValue::normalize($this->field(), [['concept' => '', 'amount' => '']]);

        self::assertSame([], $rows);
        self::assertNull(MatrixValue::encode($rows));
        self::assertSame([], MatrixValue::decode(null));
        self::assertSame([], MatrixValue::decode('not json'));
    }

    public function test_it_rejects_unknown_columns_and_bad_cells(): void
    {
        foreach ([
            [['nope' => 'x']],
            [['amount' => 'abc']],
            'texto',
            ['a' => 1],
        ] as $bad) {
            try {
                MatrixValue::normalize($this->field(), $bad);
                self::fail('Expected the value to be rejected.');
            } catch (InvalidMatrixValueException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
