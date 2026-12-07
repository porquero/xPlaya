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

    public function test_the_form_always_offers_every_slot(): void
    {
        $form = ReportFormParser::formFrom(null);

        self::assertCount(ReportFormParser::MEASURE_SLOTS, $form['measures']);
        self::assertCount(ReportFormParser::FILTER_SLOTS, $form['filters']);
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
        self::assertCount(ReportFormParser::MEASURE_SLOTS, $form['measures']);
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
