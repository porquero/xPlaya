<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;
use Xplaya\Core\Access\Contract\SystemSettingGatewayInterface;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\LabelResolver;
use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\LocaleContext;
use Xplaya\Core\Http\RelatedPathValues;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeEntityMetas;

final class RelatedPathValuesTest extends TestCase
{
    private FakeEntityMetas $metas;

    /** @var list<string> */
    private array $finds = [];

    protected function setUp(): void
    {
        $this->metas = FakeEntityMetas::standard();
        $this->finds = [];
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $data
     * @param list<string> $denied entity types the actor cannot read
     */
    private function resolver(array $data, array $denied = []): RelatedPathValues
    {
        $access = $this->createStub(DataAccessInterface::class);
        $access->method('find')->willReturnCallback(function (string $type, string $id) use ($data, $denied): ?array {
            $this->finds[] = $type . ':' . $id;
            if (in_array($type, $denied, true)) {
                throw new AccessDeniedException($type, Action::Read);
            }

            return $data[$type][$id] ?? null;
        });

        $gateway = $this->createStub(LabelGatewayInterface::class);
        $gateway->method('findAll')->willReturn([]);
        $labels = new Labels(new LabelResolver($gateway), new LocaleContext(new RequestStack(), 'es_ES', ['es_ES']));
        $settings = new SystemSettingsAdministrator($this->createStub(SystemSettingGatewayInterface::class), $this->createStub(SecretCipherInterface::class));

        return new RelatedPathValues($access, $this->metas, $labels, $settings);
    }

    private function actor(): UserContext
    {
        return new UserContext('user-1', [], [], UserType::Regular);
    }

    public function test_it_shows_a_field_of_the_related_record(): void
    {
        $resolver = $this->resolver(['Producto' => ['p1' => ['id' => 'p1', 'name' => 'Tornillo']]]);
        $rows = $resolver->withValues($this->metas->get('VentaLinea'), [['id' => 'l1', 'productoId' => 'p1']], ['id', 'producto.name'], $this->actor());

        self::assertSame('Tornillo', $rows[0]['producto.name']);
    }

    public function test_it_follows_two_hops(): void
    {
        $resolver = $this->resolver([
            'Venta' => ['v1' => ['id' => 'v1', 'clienteId' => 'c1']],
            'Cliente' => ['c1' => ['id' => 'c1', 'name' => 'Acme']],
        ]);
        $rows = $resolver->withValues($this->metas->get('VentaLinea'), [['id' => 'l1', 'ventaId' => 'v1']], ['venta.cliente.name'], $this->actor());

        self::assertSame('Acme', $rows[0]['venta.cliente.name']);
    }

    public function test_it_hides_the_value_silently_when_the_actor_cannot_read_the_entity(): void
    {
        $resolver = $this->resolver(['Producto' => ['p1' => ['id' => 'p1', 'name' => 'Tornillo']]], denied: ['Producto']);
        $rows = $resolver->withValues($this->metas->get('VentaLinea'), [['id' => 'l1', 'productoId' => 'p1']], ['producto.name'], $this->actor());

        self::assertArrayNotHasKey('producto.name', $rows[0]);
    }

    public function test_it_hides_the_value_when_an_intermediate_hop_is_denied(): void
    {
        $resolver = $this->resolver([
            'Venta' => ['v1' => ['id' => 'v1', 'clienteId' => 'c1']],
            'Cliente' => ['c1' => ['id' => 'c1', 'name' => 'Acme']],
        ], denied: ['Venta']);
        $rows = $resolver->withValues($this->metas->get('VentaLinea'), [['id' => 'l1', 'ventaId' => 'v1']], ['venta.cliente.name'], $this->actor());

        self::assertArrayNotHasKey('venta.cliente.name', $rows[0]);
    }

    public function test_it_hides_the_value_when_the_field_comes_back_masked(): void
    {
        // A field the role may not read is not in the record that find() returns.
        $resolver = $this->resolver(['Producto' => ['p1' => ['id' => 'p1']]]);
        $rows = $resolver->withValues($this->metas->get('VentaLinea'), [['id' => 'l1', 'productoId' => 'p1']], ['producto.name'], $this->actor());

        self::assertArrayNotHasKey('producto.name', $rows[0]);
    }

    public function test_it_leaves_the_row_alone_when_the_link_is_empty(): void
    {
        $resolver = $this->resolver([]);
        $rows = $resolver->withValues($this->metas->get('VentaLinea'), [['id' => 'l1', 'productoId' => null]], ['producto.name'], $this->actor());

        self::assertArrayNotHasKey('producto.name', $rows[0]);
        self::assertSame([], $this->finds);
    }

    public function test_a_shared_record_is_fetched_once(): void
    {
        $resolver = $this->resolver(['Producto' => ['p1' => ['id' => 'p1', 'name' => 'Tornillo']]]);
        $resolver->withValues($this->metas->get('VentaLinea'), [
            ['id' => 'l1', 'productoId' => 'p1'],
            ['id' => 'l2', 'productoId' => 'p1'],
            ['id' => 'l3', 'productoId' => 'p1'],
        ], ['producto.name'], $this->actor());

        self::assertSame(['Producto:p1'], $this->finds);
    }

    public function test_it_ignores_an_invalid_path_without_failing(): void
    {
        $resolver = $this->resolver([]);
        $rows = $resolver->withValues($this->metas->get('VentaLinea'), [['id' => 'l1']], ['nada.name'], $this->actor());

        self::assertSame([['id' => 'l1']], $rows);
    }

    public function test_the_name_field_is_labelled_by_its_relation(): void
    {
        $label = $this->resolver([])->label($this->metas->get('VentaLinea'), 'producto.name');

        self::assertSame('Producto', $label);
    }

    public function test_any_other_field_is_labelled_by_its_own_name(): void
    {
        $label = $this->resolver([])->label($this->metas->get('VentaLinea'), 'producto.stock');

        self::assertSame('Stock', $label);
    }
}
