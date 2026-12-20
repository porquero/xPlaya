<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\RelatedPath;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeEntityMetas;

final class RelatedPathTest extends TestCase
{
    public function test_it_recognises_a_path_by_its_dot(): void
    {
        self::assertTrue(RelatedPath::isPath('producto.name'));
        self::assertFalse(RelatedPath::isPath('name'));
    }

    public function test_it_separates_own_columns_from_paths(): void
    {
        $columns = ['id', 'producto.name', 'cantidad', 'venta.cliente.name'];

        self::assertSame(['id', 'cantidad'], RelatedPath::withoutPaths($columns));
        self::assertSame(['producto.name', 'venta.cliente.name'], RelatedPath::onlyPaths($columns));
    }

    public function test_it_follows_one_hop(): void
    {
        $metas = FakeEntityMetas::standard();
        $trace = RelatedPath::trace('producto.name', $metas->get('VentaLinea'), $metas);

        self::assertCount(1, $trace['hops']);
        self::assertSame('Producto', $trace['metas'][0]->name);
        self::assertSame('name', $trace['field']->logicalName);
    }

    public function test_it_follows_two_hops(): void
    {
        $metas = FakeEntityMetas::standard();
        $trace = RelatedPath::trace('venta.cliente.name', $metas->get('VentaLinea'), $metas);

        self::assertCount(2, $trace['hops']);
        self::assertSame('Cliente', $trace['metas'][1]->name);
    }

    /** @return array<string, array{string}> */
    public static function invalidPaths(): array
    {
        return [
            'more than two hops' => ['venta.cliente.otra.name'],
            'unknown relation' => ['nada.name'],
            'a relation that is not belongsTo' => ['lineas.cantidad'],
            'unknown final field' => ['producto.noExiste'],
            'empty segment' => ['producto..name'],
            'no relation at all' => ['name'],
        ];
    }

    #[DataProvider('invalidPaths')]
    public function test_it_rejects_an_invalid_path(string $path): void
    {
        $metas = FakeEntityMetas::standard();
        $root = str_starts_with($path, 'lineas') ? $metas->get('Venta') : $metas->get('VentaLinea');

        $this->expectException(\LogicException::class);
        RelatedPath::trace($path, $root, $metas);
    }
}
