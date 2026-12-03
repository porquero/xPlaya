<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\PrintTemplateRendererInterface;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\Print\InvalidPrintTemplateException;
use Xplaya\Core\Access\Print\PrintContext;
use Xplaya\Core\Access\Print\PrintLimitExceededException;
use Xplaya\Core\Access\Print\PrintTemplateNotFoundException;
use Xplaya\Core\Access\Print\RecordPrinter;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\PrintTemplateAdministrator;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Print templates end to end against a real database: saving them, reading a
 * record and the records around it as the person printing, the limits, and
 * the PDF.
 *
 * Model: a Venta has many Linea; each Linea belongs to a Producto and to its
 * Venta. Fixture reload copied from AutomationAtomicHookTest.
 */
final class PrintTemplateTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private EntityMetaProviderInterface $entities;
    private PrintTemplateAdministrator $templates;
    private PrintTemplateRendererInterface $renderer;
    private RecordPrinter $printer;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->entities = $container->get('test.xplaya.entity_meta_provider');
        $this->templates = $container->get('test.xplaya.print_template_administrator');
        $this->renderer = $container->get('test.xplaya.print_template_renderer');
        $this->printer = $container->get('test.xplaya.record_printer');

        $this->reloadFixtures();

        $s = $container->get('test.xplaya.schema_synchronizer');
        $s->createEntity('Producto', 'producto');
        $s->addField('Producto', 'precio', 'precio', FieldType::Decimal, nullable: true);
        $s->createEntity('Venta', 'venta');
        $s->addField('Venta', 'folio', 'folio', FieldType::Int, nullable: true);
        $s->addField('Venta', 'secreto', 'secreto', FieldType::String, nullable: true);
        $s->createEntity('Linea', 'linea');
        $s->addField('Linea', 'cantidad', 'cantidad', FieldType::Decimal, nullable: true);
        $s->addField('Linea', 'subtotal', 'subtotal', FieldType::Decimal, nullable: true);
        $s->createRelation('Linea', 'Venta', 'venta', 'lineas', 'venta_id');
        $s->createRelation('Linea', 'Producto', 'producto', 'lineas', 'producto_id');
        // Fields created within the same second tie on created_at, so which one
        // is the "first list column" would be random; pin it.
        $s->setListColumns('Producto', ['name', 'detail', 'precio']);
        $s->setListColumns('Venta', ['name', 'detail', 'folio', 'secreto']);
        $s->setListColumns('Linea', ['name', 'detail', 'cantidad', 'subtotal']);

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    private function reloadFixtures(): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }

            $sql = preg_replace('/--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
    }

    /** @return array{venta: string, lineas: list<string>} */
    private function seedSale(int $lineCount = 2): array
    {
        $pan = $this->dataAccess->create('Producto', ['name' => 'Pan amasado', 'precio' => 100], $this->camila);
        $venta = $this->dataAccess->create('Venta', ['name' => 'Venta uno', 'folio' => 7, 'secreto' => 'x'], $this->camila);
        $lineas = [];
        for ($i = 1; $i <= $lineCount; $i++) {
            if ($i > 1 && $lineCount <= 3) {
                // created_at has one-second resolution: a few lines need distinct seconds for a stable order.
                sleep(1);
            }
            $lineas[] = $this->dataAccess->create('Linea', ['name' => 'L' . $i, 'cantidad' => $i, 'subtotal' => 1000 * $i, 'ventaId' => $venta, 'productoId' => $pan], $this->camila);
        }

        return ['venta' => $venta, 'lineas' => $lineas];
    }

    private function createTemplate(string $body, string $name = 'Comprobante', string $entity = 'Venta', ?string $pattern = null): string
    {
        return $this->templates->create($entity, $name, null, $body, null, 'A4', 'portrait', 25, 20, $pattern);
    }

    private function renderBody(string $body, string $venta, ?UserContext $actor = null): string
    {
        $actor ??= $this->camila;
        $context = new PrintContext($this->dataAccess, $this->entities, $actor);
        $row = $this->dataAccess->find('Venta', $venta, $actor);
        self::assertNotNull($row);

        $template = $this->templates->find($this->createTemplate($body, 'T' . bin2hex(random_bytes(3))));
        $html = $this->renderer->renderDocument($template, ['registro' => $context->record('Venta', $row, 0), 'sistema' => []]);

        return preg_match('~<div class="xp-body">(.*)</div></body>~s', $html, $m) === 1 ? $m[1] : $html;
    }

    public function test_a_record_its_single_relation_and_its_collection_print(): void
    {
        $sale = $this->seedSale();

        $out = $this->renderBody(
            '{{ registro.name|upper }}|{{ registro.folio|padLeft(5) }}|{% for l in registro.lineas %}{{ l.producto.name|left(3) }}:{{ l.subtotal|number }};{% endfor %}|{{ registro.lineas|sumBy("subtotal")|money }}|{{ registro.lineas|length }}',
            $sale['venta'],
        );

        self::assertSame('VENTA UNO|00007|Pan:1.000;Pan:2.000;|$3.000|2', $out);
    }

    public function test_the_printed_relation_goes_both_ways_and_a_nested_hop_works(): void
    {
        $sale = $this->seedSale();

        self::assertSame('Venta uno', $this->renderBody('{% for l in registro.lineas|slice(0, 1) %}{{ l.venta.name }}{% endfor %}', $sale['venta']));
        self::assertSame('Pan amasado|Pan amasado', $this->renderBody('{% for l in registro.lineas %}{{ l.producto }}{{ loop.last ? "" : "|" }}{% endfor %}', $sale['venta']), 'a record printed as text shows its first list column');
        self::assertSame('Pan amasado', $this->renderBody('{% for l in registro.lineas|slice(0, 1) %}{{ l.producto.name }}{% endfor %}', $sale['venta']));
    }

    public function test_the_same_related_record_is_loaded_once_per_printout(): void
    {
        $sale = $this->seedSale(3);
        $context = new PrintContext($this->dataAccess, $this->entities, $this->camila);
        $row = $this->dataAccess->find('Venta', $sale['venta'], $this->camila);

        $venta = $context->record('Venta', $row, 0);
        $products = [];
        foreach ($venta['lineas'] as $linea) {
            $products[] = $linea['producto'];
        }

        self::assertCount(3, $products);
        self::assertSame($products[0], $products[1], 'one Producto, one object, for every line');
        self::assertSame($products[0], $products[2]);
    }

    public function test_a_field_or_record_out_of_reach_prints_empty(): void
    {
        $sale = $this->seedSale();

        // Reads Venta, but has no access at all to Linea nor Producto.
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level) VALUES ('role-ventas', 'Venta', 'read', 'all')");
        $reader = new UserContext('user-lector', ['role-ventas'], [], UserType::Regular);

        $out = $this->renderBody('[{{ registro.name }}][{% for l in registro.lineas %}{{ l.name }}{% endfor %}][{{ registro.lineas|length }}]', $sale['venta'], $reader);

        self::assertSame('[Venta uno][][0]', $out);
    }

    public function test_a_field_without_access_does_not_print(): void
    {
        $sale = $this->seedSale();
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level) VALUES ('role-ventas', 'Venta', 'read', 'all')");
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission_field (role_id, entity_type, field, can_read, can_edit) VALUES ('role-ventas', 'Venta', 'secreto', 0, 0)");
        $reader = new UserContext('user-lector', ['role-ventas'], [], UserType::Regular);

        self::assertSame('[x]', $this->renderBody('[{{ registro.secreto }}]', $sale['venta']));
        self::assertSame('[]', $this->renderBody('[{{ registro.secreto }}]', $sale['venta'], $reader));
    }

    public function test_a_printout_that_chains_too_many_relations_fails_instead_of_printing_incomplete(): void
    {
        $sale = $this->seedSale();
        $context = new PrintContext($this->dataAccess, $this->entities, $this->camila);

        self::assertNotNull($context->find('Venta', $sale['venta'], PrintContext::MAX_DEPTH));

        $this->expectException(PrintLimitExceededException::class);
        $context->find('Venta', $sale['venta'], PrintContext::MAX_DEPTH + 1);
    }

    public function test_more_related_rows_than_the_limit_fails(): void
    {
        $sale = $this->seedSale(PrintContext::MAX_ROWS + 1);
        $context = new PrintContext($this->dataAccess, $this->entities, $this->camila);
        $venta = $context->record('Venta', $this->dataAccess->find('Venta', $sale['venta'], $this->camila) ?? [], 0);

        $this->expectException(PrintLimitExceededException::class);
        $venta['lineas'];
    }

    public function test_it_prints_a_pdf_with_a_safe_file_name(): void
    {
        $sale = $this->seedSale();
        $id = $this->createTemplate('<p>{{ registro.name }}</p>', 'Comprobante', 'Venta', 'Venta Ñandú / {{ registro.folio }}');

        $document = $this->printer->print($id, 'Venta', $sale['venta'], $this->camila);

        self::assertStringStartsWith('%PDF-', $document->pdf);
        self::assertSame('Venta-Nandu-7.pdf', $document->fileName);
    }

    public function test_without_a_pattern_the_file_is_named_after_the_template_and_the_record(): void
    {
        $sale = $this->seedSale();
        $id = $this->createTemplate('x', 'Mi comprobante');

        self::assertSame('Mi-comprobante-' . $sale['venta'] . '.pdf', $this->printer->print($id, 'Venta', $sale['venta'], $this->camila)->fileName);
    }

    public function test_a_record_out_of_reach_or_a_wrong_entity_or_an_inactive_template_is_not_found(): void
    {
        $sale = $this->seedSale();
        $id = $this->createTemplate('x');
        $nobody = new UserContext('user-nadie', [], [], UserType::Regular);

        foreach ([
            fn () => $this->printer->print($id, 'Venta', $sale['venta'], $nobody),
            fn () => $this->printer->print($id, 'Producto', $sale['venta'], $this->camila),
            fn () => $this->printer->print($id, 'Venta', 'no-existe', $this->camila),
            fn () => $this->printer->print('nope', 'Venta', $sale['venta'], $this->camila),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('must not print');
            } catch (PrintTemplateNotFoundException) {
                self::assertTrue(true);
            }
        }

        $this->templates->update($id, 'Comprobante', null, 'x', null, 'A4', 'portrait', 25, 20, null, false);
        $this->expectException(PrintTemplateNotFoundException::class);
        $this->printer->print($id, 'Venta', $sale['venta'], $this->camila);
    }

    public function test_an_administrator_preview_may_print_an_inactive_template(): void
    {
        $sale = $this->seedSale();
        $id = $this->createTemplate('x');
        $this->templates->update($id, 'Comprobante', null, 'x', null, 'A4', 'portrait', 25, 20, null, false);

        self::assertStringStartsWith('%PDF-', $this->printer->print($id, 'Venta', $sale['venta'], $this->camila, allowInactive: true)->pdf);
    }

    public function test_several_templates_per_entity_and_only_the_active_ones_are_offered(): void
    {
        $a = $this->createTemplate('a', 'Uno');
        $this->createTemplate('b', 'Dos');
        $this->createTemplate('c', 'Otra entidad', 'Producto');
        $this->templates->update($a, 'Uno', null, 'a', null, 'A4', 'portrait', 25, 20, null, false);

        self::assertSame(['Dos'], array_map(static fn ($t) => $t->name, $this->templates->activeFor('Venta')));
        self::assertCount(3, $this->templates->all());
    }

    public function test_a_template_with_problems_is_refused_with_every_problem_at_once(): void
    {
        $this->createTemplate('ok', 'Repetida');

        try {
            $this->templates->create('Venta', 'repetida', '{% include "x" %}', '{{ a|raw }}', null, 'A3', 'sideways', 500, -1, null);
            self::fail('must be refused');
        } catch (InvalidPrintTemplateException $e) {
            $text = implode("\n", $e->issues);
            self::assertStringContainsString('ya hay otra plantilla', $text);
            self::assertStringContainsString('Cabecera', $text);
            self::assertStringContainsString('Cuerpo', $text);
            self::assertStringContainsString('Papel', $text);
            self::assertStringContainsString('Orientación', $text);
            self::assertStringContainsString('Alto de la cabecera', $text);
            self::assertStringContainsString('Alto del pie', $text);
        }
    }

    public function test_an_unknown_entity_and_an_empty_body_are_refused(): void
    {
        $this->expectException(InvalidPrintTemplateException::class);
        $this->templates->create('Nada', 'X', null, '   ', null, 'A4', 'portrait', 25, 20, null);
    }

    public function test_delete_is_logical_and_the_entity_of_a_template_never_changes(): void
    {
        $id = $this->createTemplate('x');
        $this->templates->delete($id);

        self::assertSame([], $this->templates->all());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM xplaya_print_template WHERE id = ? AND deleted = 1', [$id]));
        $this->expectException(\LogicException::class);
        $this->templates->find($id);
    }

    public function test_the_print_permission_is_global_and_granted_to_nobody_by_default(): void
    {
        $permissions = self::getContainer()->get('test.xplaya.global_permissions');
        self::assertInstanceOf(GlobalPermissionResolver::class, $permissions);

        self::assertTrue(GlobalPermission::Print->isEnforced());
        self::assertFalse($permissions->grants($this->camila, GlobalPermission::Print), 'not even Administrator has it until a role is given it');

        $this->connection->executeStatement("INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES ('role-admin', 'print', 'yes')");

        // The resolver remembers what it answered during a request.
        self::ensureKernelShutdown();
        self::bootKernel();
        self::assertTrue(self::getContainer()->get('test.xplaya.global_permissions')->grants($this->camila, GlobalPermission::Print));
    }
    public function test_names_the_entity_does_not_have_are_pointed_out(): void
    {
        $id = $this->createTemplate(
            '{{ registro.folio }} {{ registro.totl }} {% for l in registro.lineas %}{{ l.cantidad }} {{ l.producto.name }} {{ l.precioo }}{% endfor %} {{ registro.raw.cualquiera }} {{ registro.id }}',
        );

        self::assertSame([
            '«registro.totl»: «totl» no es un campo ni una relación de «Venta».',
            '«l.precioo»: «precioo» no es un campo ni una relación de «Linea».',
        ], $this->templates->unknownNames($this->templates->find($id)));

        $clean = $this->createTemplate('{{ registro.name }}{{ registro.lineas|length }}', 'Limpia');
        self::assertSame([], $this->templates->unknownNames($this->templates->find($clean)));
    }
}
