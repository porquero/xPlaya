<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure\Print;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Print\PrintRenderException;
use Xplaya\Core\Access\Print\PrintTemplate;
use Xplaya\Core\Infrastructure\Pdf\DompdfRenderer;
use Xplaya\Core\Infrastructure\Print\TwigPrintTemplateRenderer;

final class TwigPrintTemplateRendererTest extends TestCase
{
    private function template(string $body, ?string $header = null, ?string $footer = null): PrintTemplate
    {
        return new PrintTemplate('t1', 'Venta', 'Venta', $header, $body, $footer, 'A4', 'portrait', 25, 20, null, true, 1);
    }

    /** @param array<string, mixed> $variables */
    private function body(string $source, array $variables = []): string
    {
        $html = (new TwigPrintTemplateRenderer())->renderDocument($this->template($source), $variables);

        return preg_match('~<div class="xp-body">(.*)</div></body>~s', $html, $m) === 1 ? $m[1] : $html;
    }

    public function test_formats_and_text_filters(): void
    {
        $out = $this->body("{{ n|number(2) }}|{{ n|money }}|{{ t|upper }}|{{ t|left(3) }}|{{ t|truncate(5) }}|{{ f|fecha('d/m/Y') }}|{{ x|default('—') }}", [
            'n' => 1234.5, 't' => 'camión grande', 'f' => '2026-03-05', 'x' => null,
        ]);

        // The HTML escaper turns the single "&" of nothing; the ellipsis is plain text.
        self::assertSame('1.234,50|$1.235|CAMIÓN GRANDE|cam|camió…|05/03/2026|—', $out);
    }

    public function test_values_are_escaped_and_there_is_no_raw(): void
    {
        self::assertSame('&lt;script&gt;x&lt;/script&gt;', $this->body('{{ v }}', ['v' => '<script>x</script>']));

        $this->expectException(PrintRenderException::class);
        $this->body('{{ v|raw }}', ['v' => '<b>']);
    }

    /** @return iterable<string, array{string}> */
    public static function forbidden(): iterable
    {
        yield 'include' => ['{% include "x" %}'];
        yield 'extends' => ['{% extends "x" %}'];
        yield 'macro' => ['{% macro a() %}x{% endmacro %}'];
        yield 'apply' => ['{% apply upper %}x{% endapply %}'];
        yield 'function' => ['{{ constant("PHP_VERSION") }}'];
        yield 'range' => ['{{ range(1, 3)|join(",") }}'];
        yield 'filter map' => ['{{ [1]|map(v => v)|join }}'];
        yield 'filter raw' => ['{{ "a"|raw }}'];
        yield 'method call' => ['{{ registro.raw() }}'];
        yield 'method call on a relation' => ['{{ registro.cliente.getName() }}'];
    }

    #[DataProvider('forbidden')]
    public function test_the_sandbox_refuses_what_it_does_not_offer(string $source): void
    {
        $issues = (new TwigPrintTemplateRenderer())->validate($source, 'Cuerpo');

        self::assertNotSame([], $issues, 'must be refused when saved');
        self::assertStringStartsWith('Cuerpo', $issues[0]);
    }

    public function test_a_syntax_error_is_reported_with_the_part_and_the_line(): void
    {
        $issues = (new TwigPrintTemplateRenderer())->validate("uno\n{% for x in %}", 'Pie de página');

        self::assertCount(1, $issues);
        self::assertStringContainsString('Pie de página', $issues[0]);
        self::assertStringContainsString('línea 2', $issues[0]);
    }

    public function test_a_valid_template_with_loops_and_conditions_is_accepted(): void
    {
        $source = '{% for l in registro.lineas %}{% if l.cantidad > 1 %}{{ l.nombre|upper }}{% endif %}{% endfor %}{% set t = 3 %}{{ t|number(1) }}';

        self::assertSame([], (new TwigPrintTemplateRenderer())->validate($source, 'Cuerpo'));
    }

    public function test_a_missing_variable_prints_empty(): void
    {
        self::assertSame('[]', $this->body('[{{ registro.cliente.name }}]', ['registro' => null]));
    }

    public function test_the_three_parts_come_out_in_one_document(): void
    {
        $html = (new TwigPrintTemplateRenderer())->renderDocument(
            $this->template('{{ a }}', '<h1>{{ a }}</h1>', 'Pag <span class="xp-page-number"></span>'),
            ['a' => 'Hola'],
        );

        self::assertStringContainsString('<div class="xp-header"><h1>Hola</h1></div>', $html);
        self::assertStringContainsString('<div class="xp-body">Hola</div>', $html);
        self::assertStringContainsString('xp-page-number', $html);
    }

    public function test_dompdf_produces_a_pdf_with_accents_and_many_pages(): void
    {
        $html = (new TwigPrintTemplateRenderer())->renderDocument(
            $this->template('{% for i in rows %}<p>{{ i }} Camión ñandú áéíóú €</p>{% endfor %}', 'Cabecera Ñ', 'Pie'),
            ['rows' => range(1, 300)],
        );

        $pdf = (new DompdfRenderer(sys_get_temp_dir() . '/xplaya_print_test'))->render($html, 'A4', 'portrait');

        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertGreaterThan(1000, strlen($pdf));
    }

    public function test_dompdf_never_fetches_remote_images(): void
    {
        $started = microtime(true);
        $pdf = (new DompdfRenderer(sys_get_temp_dir() . '/xplaya_print_test'))->render('<html><body><img src="http://10.255.255.1/x.png">ok</body></html>', 'A4', 'portrait');

        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertLessThan(5.0, microtime(true) - $started, 'a remote image must be ignored, not waited for');
    }
}
