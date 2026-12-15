<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Dashboard\ChartType;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Query\DateGranularity;
use Xplaya\Core\Access\Query\MeasureFunction;
use Xplaya\Core\Http\ReportFormParser;

final class ReportFormParserTest extends TestCase
{
    public function test_a_value_with_commas_is_a_list_and_a_single_one_is_a_scalar(): void
    {
        self::assertSame('Retail', ReportFormParser::valuesFrom(' Retail '));
        self::assertSame(['Retail', 'Banca'], ReportFormParser::valuesFrom('Retail, Banca,'));
        self::assertNull(ReportFormParser::valuesFrom(' , '));
    }

    public function test_a_new_form_starts_with_one_measure_and_every_filter_slot(): void
    {
        $form = ReportFormParser::formFrom(null);

        self::assertCount(1, $form['measures']);
        self::assertCount(1, $form['filters']);
        self::assertSame('', $form['measures'][0]['function']);
    }

    public function test_a_counter_ignores_a_leftover_group_and_a_list_ignores_the_measures(): void
    {
        $meta = $this->meta();
        $posted = [
            'chart' => 'kpi',
            'measures' => [['function' => 'count', 'alias' => 'Total']],
            'groupBy' => 'status',
            'periodField' => 'createdAt',
        ];

        $kpi = ReportFormParser::definitionFrom($posted, $meta);
        self::assertSame(ChartType::Kpi, $kpi->chart);
        self::assertNull($kpi->groupBy);
        self::assertCount(1, $kpi->measures);
        self::assertSame(MeasureFunction::Count, $kpi->measures[0]->function);

        $list = ReportFormParser::definitionFrom(['chart' => 'list'] + $posted, $meta);
        self::assertSame([], $list->measures);
        self::assertNull($list->periodField);
    }

    public function test_an_average_of_minutes_keeps_its_start_field_and_survives_the_round_trip(): void
    {
        $posted = ['chart' => 'kpi', 'measures' => [['function' => 'avgMinutes', 'alias' => 'Respuesta', 'field' => 'createdAt', 'fromField' => 'modifiedAt']]];

        $definition = ReportFormParser::definitionFrom($posted, $this->meta());
        $measure = $definition->measures[0];
        self::assertSame(MeasureFunction::AvgMinutes, $measure->function);
        self::assertSame('modifiedAt', $measure->fromField);
        self::assertSame('createdAt', $measure->field);

        $again = \Xplaya\Core\Access\Dashboard\ReportDefinition::fromArray($definition->toArray());
        self::assertSame('modifiedAt', $again->measures[0]->fromField);

        $other = ReportFormParser::definitionFrom(['measures' => [['function' => 'sum', 'field' => 'amount', 'fromField' => 'modifiedAt']]] + $posted, $this->meta());
        self::assertNull($other->measures[0]->fromField);
    }

    public function test_a_granularity_is_kept_only_on_a_date_field(): void
    {
        $meta = $this->meta();

        $onDate = ReportFormParser::definitionFrom(['chart' => 'bar', 'groupBy' => 'createdAt', 'groupGranularity' => 'month'], $meta);
        self::assertSame(DateGranularity::Month, $onDate->groupGranularity);

        $onText = ReportFormParser::definitionFrom(['chart' => 'bar', 'groupBy' => 'status', 'groupGranularity' => 'month'], $meta);
        self::assertNull($onText->groupGranularity);
    }

    public function test_a_refused_form_is_shown_again_as_it_was_typed(): void
    {
        $form = ReportFormParser::formFromPost([
            'name' => 'Ventas',
            'chart' => 'bar',
            'measures' => [['function' => 'sum', 'field' => 'amount']],
            'filters' => [['field' => 'status', 'value' => 'a, b']],
        ]);

        self::assertSame('Ventas', $form['name']);
        self::assertSame('sum', $form['measures'][0]['function']);
        self::assertSame('amount', $form['measures'][0]['field']);
        self::assertSame('a, b', $form['filters'][0]['value']);
        self::assertCount(1, $form['measures']);
    }

    public function test_each_measure_keeps_its_own_format(): void
    {
        $definition = ReportFormParser::definitionFrom([
            'chart' => 'kpi',
            'measures' => [
                ['function' => 'count', 'alias' => 'Total', 'format' => 'number'],
                ['function' => 'ratio', 'alias' => 'Avance', 'format' => 'percent'],
            ],
        ], $this->meta());

        self::assertSame('number', $definition->formatOf('Total'));
        self::assertSame('percent', $definition->formatOf('Avance'));

        $form = ReportFormParser::formFrom(new \Xplaya\Core\Access\Dashboard\Report('r', 'X', 'Ent', $definition));
        self::assertCount(2, $form['measures']);
        self::assertSame('percent', $form['measures'][1]['format']);
    }

    private function meta(): EntityMeta
    {
        $fields = [
            new FieldDefinition('status', 'status', FieldType::String),
            new FieldDefinition('createdAt', 'created_at', FieldType::DateTime),
        ];

        return new EntityMeta(
            name: 'Deal',
            table: 'deal',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: $fields,
            relations: [],
            layout: new \Xplaya\Core\Access\Meta\Layout([], []),
        );
    }
}
