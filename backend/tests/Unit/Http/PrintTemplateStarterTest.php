<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Http\Controller\PrintTemplateFormPageController;

final class PrintTemplateStarterTest extends TestCase
{
    /** @return array{name: string, label: string, isLongText: bool} */
    private function field(string $name, string $label, bool $long = false): array
    {
        return ['name' => $name, 'label' => $label, 'isLongText' => $long];
    }

    public function test_five_short_fields_make_two_rows_and_the_last_is_padded_with_empty_cells(): void
    {
        $fields = [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $fields[] = $this->field($name, strtoupper($name));
        }

        $html = PrintTemplateFormPageController::starterFor('Tarea', $fields);

        self::assertSame(2, substr_count($html, '<tr>') - 1, 'two grid rows besides the header');
        self::assertSame(8, substr_count($html, 'width:25%'));
        self::assertSame(3, substr_count($html, 'width:25%; padding:0 8px 6px 0"></td>') + substr_count($html, 'width:25%; padding:0 0 6px 0"></td>'));
        self::assertStringContainsString('{{ registro.e }}', $html);
        self::assertStringContainsString('{{ registro.createdAt }}', $html);
        self::assertStringContainsString('<div style="font-weight:600">{{ registro.a }}</div>', $html);
        self::assertSame(1, substr_count($html, 'font-weight:600'));
    }

    public function test_a_long_text_field_leaves_the_grid_and_becomes_its_own_block(): void
    {
        $html = PrintTemplateFormPageController::starterFor('Tarea', [
            $this->field('name', 'Nombre'),
            $this->field('description', 'Descripción', true),
        ]);

        self::assertStringContainsString('white-space:pre-line">{{ registro.description }}', $html);
        self::assertSame(1, substr_count($html, 'border-top:1px solid #d1d5db'));
        self::assertSame(1, substr_count($html, 'text-transform:uppercase') - 1, 'only the short field label is in the grid');
    }

    public function test_labels_are_escaped(): void
    {
        $html = PrintTemplateFormPageController::starterFor('A & B', [$this->field('x', '<b>Tipo</b> & más')]);

        self::assertStringContainsString('A &amp; B', $html);
        self::assertStringContainsString('&lt;b&gt;Tipo&lt;/b&gt; &amp; más', $html);
        self::assertStringNotContainsString('<b>Tipo', $html);
    }

    public function test_without_fields_only_the_header_remains(): void
    {
        $html = PrintTemplateFormPageController::starterFor('Tarea', []);

        self::assertSame(1, substr_count($html, '<table'));
        self::assertStringNotContainsString('width:25%', $html);
        self::assertStringNotContainsString('border-top', $html);
    }
}
