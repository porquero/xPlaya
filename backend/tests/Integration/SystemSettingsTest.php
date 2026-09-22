<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\SystemSettingGatewayInterface;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;

/**
 * Modulo de monedas + configuracion general (B036), end to end contra el
 * contenedor real y una base real: la entidad Moneda sembrada como
 * DB-defined (database/schema.sql, seccion 5d) y la fila unica de
 * xplaya_system_setting (seccion 5e), leidas/escritas a traves de
 * SystemSettingsAdministrator/PdoSystemSettingGateway.
 *
 * Fixture reload copiado de MenuAdministrationTest::reloadFixtures() -
 * ver esa clase para el porque del regex de comentarios.
 */
final class SystemSettingsTest extends KernelTestCase
{
    private Connection $connection;
    private SystemSettingGatewayInterface $gateway;
    private SystemSettingsAdministrator $administrator;
    private EntityMetaProviderInterface $entities;
    private DataAccessInterface $dataAccess;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->gateway = $container->get(SystemSettingGatewayInterface::class);
        $this->administrator = $container->get('test.xplaya.system_settings_administrator');
        $this->entities = $container->get(EntityMetaProviderInterface::class);
        $this->dataAccess = $container->get(DataAccessInterface::class);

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

    public function test_moneda_is_recognized_as_an_entity_with_the_expected_layout_order(): void
    {
        self::assertTrue($this->entities->has('Moneda'));

        $meta = $this->entities->get('Moneda');

        // El punto central del ajuste de esta entrega (B036): 'name'
        // tiene que quedar primero pese a que los cuatro campos de
        // negocio se siembran con el mismo NOW() - database/schema.sql
        // escalona created_at un segundo por fila para lograrlo, ya que
        // SchemaGateway::findReadyFields() desempata por
        // "created_at ASC, id ASC" y los ids no ordenan alfabeticamente
        // en el orden deseado.
        self::assertSame('name', $meta->layout->listFields[0]);
        self::assertSame(
            ['name', 'detail', 'codigo', 'tasaConversion'],
            $meta->layout->listFields,
        );
    }

    public function test_the_seeded_currency_is_reachable_through_data_access_with_name_as_its_label(): void
    {
        $actor = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $result = $this->dataAccess->list('Moneda', new QueryCriteria(orderBy: ['name' => 'asc']), $actor);

        self::assertCount(1, $result->rows);
        self::assertSame('Peso Chileno', $result->rows[0]['name']);
        self::assertSame('CLP', $result->rows[0]['codigo']);
        self::assertSame('1.00', $result->rows[0]['tasaConversion']);
    }

    public function test_the_seeded_base_currency_is_the_seeded_peso_chileno(): void
    {
        self::assertSame('moneda-clp', $this->gateway->findBaseCurrencyId());
        self::assertSame('moneda-clp', $this->administrator->getBaseCurrencyId());
    }

    public function test_setting_a_new_base_currency_persists_and_reads_back(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_moneda (id, name, detail, codigo, tasa_conversion, created_at, modified_at, deleted)
             VALUES ('moneda-usd', 'Dólar estadounidense', NULL, 'USD', 900.00, NOW(), NOW(), 0)"
        );

        $this->administrator->setBaseCurrencyId('moneda-usd');

        self::assertSame('moneda-usd', $this->administrator->getBaseCurrencyId());
        self::assertSame('moneda-usd', $this->gateway->findBaseCurrencyId());
    }

    public function test_clearing_the_base_currency_with_null_or_blank_both_store_null(): void
    {
        $this->administrator->setBaseCurrencyId(null);
        self::assertNull($this->administrator->getBaseCurrencyId());

        // Vuelve a fijarse, y despues se limpia con una cadena vacia -
        // SystemSettingsAdministrator::setBaseCurrencyId() trata las dos
        // formas igual (ver su docblock).
        $this->administrator->setBaseCurrencyId('moneda-clp');
        self::assertSame('moneda-clp', $this->administrator->getBaseCurrencyId());

        $this->administrator->setBaseCurrencyId('  ');
        self::assertNull($this->administrator->getBaseCurrencyId());
    }
}
