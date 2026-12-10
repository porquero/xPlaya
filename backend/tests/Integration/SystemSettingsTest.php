<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\SystemSettingGatewayInterface;
use Xplaya\Core\Access\Meta\DateDisplayFormat;
use Xplaya\Core\Access\Meta\TimeDisplayFormat;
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

        // Moneda se lista por su codigo ("CLP"): una fila de layout de
        // lista guardada en el seed lo pone primero, y es la etiqueta
        // que muestra cualquier selector que apunte a Moneda.
        self::assertSame('codigo', $meta->layout->listFields[0]);
        self::assertSame(
            ['codigo', 'name', 'tasaConversion'],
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

    /**
     * B045: a diferencia de la moneda base (que devuelve null "sin
     * inventar nada"), formato de fecha/hora sin configurar cae a un
     * default (Ymd/H24) - ver el docblock de
     * SystemSettingsAdministrator::getDateFormat().
     */
    public function test_date_and_time_format_default_when_unconfigured(): void
    {
        self::assertNull($this->gateway->findDateFormat());
        self::assertNull($this->gateway->findTimeFormat());
        self::assertSame(DateDisplayFormat::Ymd, $this->administrator->getDateFormat());
        self::assertSame(TimeDisplayFormat::H24, $this->administrator->getTimeFormat());
    }

    public function test_setting_a_date_and_time_format_persists_and_reads_back(): void
    {
        $this->administrator->setDateFormat('dmy');
        $this->administrator->setTimeFormat('12h');

        self::assertSame(DateDisplayFormat::Dmy, $this->administrator->getDateFormat());
        self::assertSame(TimeDisplayFormat::H12, $this->administrator->getTimeFormat());
        self::assertSame('dmy', $this->gateway->findDateFormat());
        self::assertSame('12h', $this->gateway->findTimeFormat());
    }

    public function test_clearing_the_date_format_with_null_or_blank_both_revert_to_the_default(): void
    {
        $this->administrator->setDateFormat('mdy');
        self::assertSame(DateDisplayFormat::Mdy, $this->administrator->getDateFormat());

        $this->administrator->setDateFormat('');
        self::assertSame(DateDisplayFormat::Ymd, $this->administrator->getDateFormat());

        $this->administrator->setDateFormat('mdy');
        $this->administrator->setDateFormat(null);
        self::assertSame(DateDisplayFormat::Ymd, $this->administrator->getDateFormat());
    }

    public function test_an_unknown_date_format_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->administrator->setDateFormat('not-a-real-format');
    }

    public function test_an_unknown_time_format_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->administrator->setTimeFormat('not-a-real-format');
    }

    /**
     * Setear un valor no pisa el otro - las dos columnas nuevas
     * (date_format/time_format) y base_currency_id conviven en la misma
     * fila unica, mismo motivo por el que
     * Resources/views/admin/settings/index.html.twig manda los tres
     * valores ocultos en cada uno de sus dos <form>.
     */
    public function test_setting_the_date_format_does_not_clear_the_base_currency(): void
    {
        $this->administrator->setBaseCurrencyId('moneda-clp');

        $this->administrator->setDateFormat('dmy');

        self::assertSame('moneda-clp', $this->administrator->getBaseCurrencyId());
    }

    public function test_the_time_zone_is_null_when_unconfigured(): void
    {
        self::assertNull($this->administrator->getTimeZone());
    }

    public function test_setting_a_time_zone_persists_and_reads_back(): void
    {
        $this->administrator->setTimeZone('America/Santiago');

        self::assertSame('America/Santiago', $this->administrator->getTimeZone());
    }

    public function test_clearing_the_time_zone_goes_back_to_the_server_zone(): void
    {
        $this->administrator->setTimeZone('America/Santiago');
        $this->administrator->setTimeZone('');

        self::assertNull($this->administrator->getTimeZone());
    }

    public function test_an_unknown_time_zone_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->administrator->setTimeZone('Mars/Olympus');
    }

    public function test_setting_the_time_zone_does_not_clear_the_other_settings(): void
    {
        $this->administrator->setBaseCurrencyId('moneda-clp');
        $this->administrator->setDateFormat('dmy');

        $this->administrator->setTimeZone('America/Santiago');

        self::assertSame('moneda-clp', $this->administrator->getBaseCurrencyId());
        self::assertSame(DateDisplayFormat::Dmy, $this->administrator->getDateFormat());
    }

    public function test_ai_settings_store_the_key_encrypted_and_keep_it_when_left_blank(): void
    {
        self::assertNull($this->administrator->apiKey());
        self::assertFalse($this->administrator->hasAiApiKey());

        $this->administrator->setAiSettings('openrouter', 'anthropic/claude-sonnet-4.6', 'sk-test-123');
        self::assertSame('openrouter', $this->administrator->provider());
        self::assertSame('sk-test-123', $this->administrator->apiKey());
        self::assertNotSame('sk-test-123', $this->gateway->findAiApiKey(), 'la clave no debe quedar en claro');

        $this->administrator->setAiSettings('claude', 'otro-modelo', '');
        self::assertSame('sk-test-123', $this->administrator->apiKey(), 'una clave en blanco conserva la guardada');
        self::assertSame('otro-modelo', $this->administrator->model());

        $this->administrator->setAiSettings('claude', '', '', clearKey: true);
        self::assertNull($this->administrator->apiKey());
        self::assertNull($this->administrator->model());
    }

    public function test_ai_settings_reject_an_unknown_provider_and_a_key_with_spaces(): void
    {
        try {
            $this->administrator->setAiSettings('otro', null, null);
            self::fail('debía rechazar el proveedor');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->administrator->setAiSettings('claude', null, 'dos palabras');
    }
}
