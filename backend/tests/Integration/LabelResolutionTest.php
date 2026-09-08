<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\Contract\LabelResolverInterface;
use Xplaya\Core\Http\Labels;

/**
 * Etiquetas/i18n (docs/27) end to end, a traves del contenedor real y una
 * base real: PdoLabelGateway lee xplaya_label (poblada por seed_demo.sql a
 * partir del ex Resources/i18n/{locale}/Account.json), LabelResolver arma
 * la cadena de fallback, y Http\Labels es lo que EntityFormFields y
 * Twig\LabelExtension realmente llaman.
 *
 * Fixture reload copiado de DataAccessTest::reloadFixtures() - ver esa
 * clase para el porque del regex de comentarios.
 */
final class LabelResolutionTest extends KernelTestCase
{
    private Connection $connection;
    private LabelGatewayInterface $gateway;
    private LabelResolverInterface $resolver;
    private Labels $labels;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->gateway = $container->get(LabelGatewayInterface::class);
        $this->resolver = $container->get(LabelResolverInterface::class);
        $this->labels = $container->get('test.xplaya.labels');

        $this->reloadFixtures();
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

    public function test_pdo_label_gateway_reads_the_seeded_catalogue(): void
    {
        $es = $this->gateway->findAll('es_ES');

        self::assertSame('Cuenta', $es['Account']);
        self::assertSame('Línea de crédito', $es['Account.creditLimit']);

        $en = $this->gateway->findAll('en_US');
        self::assertSame('Credit Limit', $en['Account.creditLimit']);
    }

    public function test_label_gateway_excludes_soft_deleted_rows(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_label (id, label_key, locale, label, deleted) VALUES ('label-test-borrada', 'Account.borrada', 'es_ES', 'No deberia verse', 1)"
        );

        self::assertArrayNotHasKey('Account.borrada', $this->gateway->findAll('es_ES'));
    }

    public function test_resolver_falls_back_to_the_given_default_for_an_unseeded_key(): void
    {
        self::assertSame(
            'Un concepto nunca traducido',
            $this->resolver->resolve('Account.unseeded', 'es_ES', 'en_US', 'Un concepto nunca traducido'),
        );
    }

    public function test_labels_field_uses_the_seeded_translation_over_the_humanized_placeholder(): void
    {
        // Sin esto, el formulario de Account mostraba el fallback
        // humanize() puro ('Credit limit') aun con la instancia en
        // español - la fila sembrada en es_ES es la que corrige eso.
        self::assertSame('Línea de crédito', $this->labels->field('Account', 'creditLimit'));
    }

    public function test_labels_field_falls_back_to_humanize_when_nothing_was_ever_translated(): void
    {
        // Contact.industry no existe en el catalogo sembrado (docs/27 solo
        // migro Account) - debe degradar al mismo placeholder de siempre,
        // nunca a una clave tecnica en blanco.
        self::assertSame('Industry', $this->labels->field('Contact', 'industry'));
    }

    public function test_labels_entity_plural_uses_the_seeded_translation(): void
    {
        self::assertSame('Cuentas', $this->labels->entityPlural('Account'));
    }
}
