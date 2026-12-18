<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Import\CsvImporter;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldEnumOption;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeDataAccess;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeEntityMetas;

final class CsvImporterTest extends TestCase
{
    private FakeDataAccess $data;
    private FakeEntityMetas $metas;
    private CsvImporter $importer;
    private UserContext $actor;

    protected function setUp(): void
    {
        $this->data = new FakeDataAccess();
        $this->metas = FakeEntityMetas::standard();
        $this->metas->add('Albergue', ['codigo' => FieldType::String, 'name' => FieldType::String, 'cupos' => FieldType::Int, 'activo' => FieldType::Bool, 'abreEl' => FieldType::Date, 'tarifa' => FieldType::Decimal], []);
        $this->importer = new CsvImporter($this->data);
        $this->actor = new UserContext('u1', [], [], UserType::Regular);
    }

    private function load(string $csv, ?string $key = null): \Xplaya\Core\Access\Import\ImportReport
    {
        $parsed = CsvImporter::parse($csv);
        $map = CsvImporter::mapColumns($parsed['headers'], ['codigo', 'name', 'cupos', 'activo', 'abreEl', 'tarifa'], static fn (string $n): string => ['codigo' => 'Código', 'name' => 'Nombre', 'cupos' => 'Cupos', 'activo' => 'Activo', 'abreEl' => 'Abre el', 'tarifa' => 'Tarifa'][$n]);

        return $this->importer->run($this->metas->get('Albergue'), $parsed['rows'], $map['map'], $map['ignored'], $key, $this->actor);
    }

    public function test_it_reads_a_semicolon_file_with_bom_and_quoted_cells(): void
    {
        $parsed = CsvImporter::parse("\xEF\xBB\xBFNombre;Cupos\r\n\"Casa; Norte\";12\r\n\"Sur\";8\r\n");
        self::assertSame(['Nombre', 'Cupos'], $parsed['headers']);
        self::assertSame([['Casa; Norte', '12'], ['Sur', '8']], $parsed['rows']);
    }

    public function test_it_detects_commas_and_converts_a_latin1_file(): void
    {
        $parsed = CsvImporter::parse(mb_convert_encoding("Nombre,Cupos\nAlbergue Ñuñoa,5\n", 'Windows-1252', 'UTF-8'));
        self::assertSame('Albergue Ñuñoa', $parsed['rows'][0][0]);
    }

    public function test_an_empty_file_or_one_without_rows_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CsvImporter::parse("Nombre;Cupos\n");
    }

    public function test_headers_match_by_label_or_name_ignoring_case_and_accents(): void
    {
        $map = CsvImporter::mapColumns(['CÓDIGO', 'nombre', 'cupos', 'Otra cosa'], ['codigo', 'name', 'cupos'], static fn (string $n): string => ['codigo' => 'Código', 'name' => 'Nombre', 'cupos' => 'Cupos'][$n]);
        self::assertSame([0 => 'codigo', 1 => 'name', 2 => 'cupos'], $map['map']);
        self::assertSame(['Otra cosa'], $map['ignored']);
    }

    public function test_values_are_turned_into_what_the_field_stores(): void
    {
        $report = $this->load("Nombre;Cupos;Activo;Abre el;Tarifa\nCasa Norte;12;sí;05-03-2026;1.234,50\nCasa Sur;7;No;2026-03-06;9,5\n");

        self::assertSame(2, $report->created);
        $rows = array_values($this->data->rows['Albergue']);
        self::assertSame(['name' => 'Casa Norte', 'cupos' => '12', 'activo' => true, 'abreEl' => '2026-03-05', 'tarifa' => '1234.50'], array_diff_key($rows[0], ['id' => 1]));
        self::assertFalse($rows[1]['activo']);
        self::assertSame('9.5', $rows[1]['tarifa']);
    }

    public function test_an_empty_cell_does_not_overwrite_and_is_not_sent(): void
    {
        $this->load("Nombre;Cupos\nCasa;\n");
        self::assertArrayNotHasKey('cupos', array_values($this->data->rows['Albergue'])[0]);
    }

    public function test_a_row_that_fails_is_reported_with_its_spreadsheet_row_and_the_rest_load(): void
    {
        $this->data->onWrite = static function (): void {
            throw new \Xplaya\Core\Access\Exception\RequiredFieldMissingException('Albergue', 'cupos');
        };
        $report = $this->load("Nombre\nA\nB\n");
        self::assertSame(0, $report->created);
        self::assertSame([2, 3], array_column($report->errors, 'row'));
        self::assertStringContainsString('cupos', $report->errors[0]['message']);
    }

    public function test_with_a_key_the_second_load_updates_instead_of_duplicating(): void
    {
        $csv = "Código;Nombre;Cupos\nA-1;Casa Norte;10\nA-2;Casa Sur;20\n";
        $first = $this->load($csv, 'codigo');
        self::assertSame([2, 0], [$first->created, $first->updated]);

        $second = $this->load("Código;Nombre;Cupos\nA-1;Casa Norte;15\nA-3;Casa Este;5\n", 'codigo');
        self::assertSame([1, 1], [$second->created, $second->updated]);
        self::assertCount(3, $this->data->rows['Albergue']);
        self::assertSame(['name' => 'Casa Norte', 'cupos' => '15'], $this->data->callsOf('update')[0]['data']);
    }

    public function test_a_row_without_the_key_value_or_with_a_duplicated_key_is_an_error(): void
    {
        $this->data->rows['Albergue'] = ['a' => ['id' => 'a', 'codigo' => 'X'], 'b' => ['id' => 'b', 'codigo' => 'X']];
        $report = $this->load("Código;Nombre\n;Sin código\nX;Repetido\n", 'codigo');
        self::assertSame([2, 3], array_column($report->errors, 'row'));
        self::assertSame(0, $report->created + $report->updated);
    }

    public function test_a_list_field_accepts_its_label_or_its_code(): void
    {
        $field = new FieldDefinition('estado', 'estado', FieldType::Enum, enumOptions: [new FieldEnumOption('abierto', 'Abierto')]);
        self::assertSame('abierto', CsvImporter::valueFor($field, 'Abierto'));
        self::assertSame('abierto', CsvImporter::valueFor($field, 'abierto'));
        self::assertSame('raro', CsvImporter::valueFor($field, 'raro'));
    }

    /** @return array{0: CsvImporter, 1: EntityMeta} */
    private function withParent(): array
    {
        $this->metas->addMeta(new EntityMeta(
            name: 'Cotizacion',
            table: 'cotizacion',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                new FieldDefinition('folio', 'folio', FieldType::String, format: FieldFormat::Autonumber),
            ],
            relations: [],
            layout: new Layout(listFields: ['folio'], detailFields: ['folio']),
        ));
        $this->metas->addMeta(new EntityMeta(
            name: 'OrdenCompra',
            table: 'orden_compra',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                new FieldDefinition('name', 'name', FieldType::String),
                new FieldDefinition('cotizacionId', 'cotizacion_id', FieldType::Id),
            ],
            relations: [new RelationDefinition('cotizacion', RelationType::BelongsTo, 'Cotizacion')],
            layout: new Layout(listFields: ['name'], detailFields: ['name']),
        ));
        $this->data->rows['Cotizacion'] = [
            'q1' => ['id' => 'q1', 'folio' => '002119'],
            'q2' => ['id' => 'q2', 'folio' => '002120'],
            'q3' => ['id' => 'q3', 'folio' => 'DUP'],
            'q4' => ['id' => 'q4', 'folio' => 'DUP'],
        ];

        return [new CsvImporter($this->data, $this->metas), $this->metas->get('OrdenCompra')];
    }

    public function test_a_parent_column_accepts_the_folio_and_the_id_and_rejects_unknown_or_ambiguous_values(): void
    {
        [$importer, $meta] = $this->withParent();
        $parsed = CsvImporter::parse("Nombre;Cotización\nA;002119\nB;q2\nC;999999\nD;DUP\n");
        $map = [0 => 'name', 1 => 'cotizacionId'];

        $report = $importer->run($meta, $parsed['rows'], $map, [], null, $this->actor);

        self::assertSame(2, $report->created);
        self::assertSame([4, 5], array_column($report->errors, 'row'));
        $created = array_column($this->data->callsOf('create'), 'data');
        self::assertSame('q1', $created[0]['cotizacionId']);
        self::assertSame('q2', $created[1]['cotizacionId']);
    }

    public function test_a_list_field_fed_by_an_entity_accepts_the_code_of_that_record(): void
    {
        $this->metas->addMeta(new EntityMeta(
            name: 'Moneda',
            table: 'moneda',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                new FieldDefinition('codigo', 'codigo', FieldType::String),
            ],
            relations: [],
            layout: new Layout(listFields: ['codigo'], detailFields: ['codigo']),
        ));
        $this->metas->addMeta(new EntityMeta(
            name: 'Venta',
            table: 'venta',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                new FieldDefinition('name', 'name', FieldType::String),
                new FieldDefinition('moneda', 'moneda_id', FieldType::Enum, enumSourceEntity: 'Moneda'),
            ],
            relations: [],
            layout: new Layout(listFields: ['name'], detailFields: ['name']),
        ));
        $this->data->rows['Moneda'] = ['m1' => ['id' => 'm1', 'codigo' => 'CLP'], 'm2' => ['id' => 'm2', 'codigo' => 'USD']];
        $importer = new CsvImporter($this->data, $this->metas);
        $parsed = CsvImporter::parse("Nombre;Moneda\nA;USD\nB;XXX\n");

        $report = $importer->run($this->metas->get('Venta'), $parsed['rows'], [0 => 'name', 1 => 'moneda'], [], null, $this->actor);

        self::assertSame(1, $report->created);
        self::assertSame([3], array_column($report->errors, 'row'));
        self::assertSame('m2', array_column($this->data->callsOf('create'), 'data')[0]['moneda']);
    }

    public function test_a_record_is_found_by_a_search_field_when_the_list_order_does_not_put_it_first(): void
    {
        $this->metas->addMeta(new EntityMeta(
            name: 'Persona',
            table: 'persona',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                new FieldDefinition('email', 'email', FieldType::String),
                new FieldDefinition('firstName', 'first_name', FieldType::String),
            ],
            relations: [],
            layout: new Layout(listFields: ['email', 'firstName'], detailFields: ['email', 'firstName']),
            searchFields: ['firstName'],
        ));
        $this->metas->addMeta(new EntityMeta(
            name: 'Visita',
            table: 'visita',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                new FieldDefinition('name', 'name', FieldType::String),
                new FieldDefinition('personaId', 'persona_id', FieldType::Id),
            ],
            relations: [],
            layout: new Layout(listFields: ['name'], detailFields: ['name']),
        ));
        $this->data->rows['Persona'] = ['p1' => ['id' => 'p1', 'email' => 'a@x.cl', 'firstName' => 'Mario']];
        $importer = new CsvImporter($this->data, $this->metas);
        $parsed = CsvImporter::parse("Nombre;Persona\nA;Mario\n");

        $report = $importer->run($this->metas->get('Visita'), $parsed['rows'], [0 => 'name', 1 => 'personaId'], ['personaId' => 'Persona'], null, $this->actor);

        self::assertSame(1, $report->created);
    }
}
