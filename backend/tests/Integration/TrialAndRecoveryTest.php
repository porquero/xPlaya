<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\MailSenderInterface;
use Xplaya\Core\Access\Contract\PasswordResetGatewayInterface;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Access\Exception\TrialLimitException;
use Xplaya\Core\Access\Password\PasswordRecovery;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Permission\UserType;

/** La prueba gratuita admite un solo usuario; la contraseña se recupera por correo. */
final class TrialAndRecoveryTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $_SERVER['XPLAYA_TRIAL'] = $_ENV['XPLAYA_TRIAL'] = str_contains($this->name(), 'a_trial_') ? '1' : '0';
        self::bootKernel();
        $this->connection = self::getContainer()->get('test.xplaya.connection');
        $this->reloadFixtures();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['XPLAYA_TRIAL'], $_ENV['XPLAYA_TRIAL']);
        parent::tearDown();
    }

    private function reloadFixtures(): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }

            foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
    }

    private function admin(): UserContext
    {
        return new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    public function test_a_trial_does_not_admit_another_user(): void
    {
        $data = self::getContainer()->get(DataAccessInterface::class);

        self::assertSame([], $data->creatableFieldNames('User', $this->admin()));
        $this->expectException(TrialLimitException::class);
        $data->create('User', ['name' => 'Otro', 'email' => 'otro@example.com', 'userType' => 'regular'], $this->admin());
    }

    public function test_without_trial_mode_users_can_be_created(): void
    {
        $data = self::getContainer()->get(DataAccessInterface::class);

        self::assertNotSame([], $data->creatableFieldNames('User', $this->admin()));
    }

    public function test_a_recovery_link_works_once(): void
    {
        $container = self::getContainer();
        $mail = new class implements MailSenderInterface {
            /** @var list<string> */
            public array $texts = [];

            public function send(string $toAddress, string $toName, string $subject, string $text): void
            {
                $this->texts[] = $text;
            }
        };
        $this->connection->executeStatement("UPDATE xplaya_user SET email = 'camila@example.com' WHERE id = 'user-camila'");
        $recovery = new PasswordRecovery(
            $container->get(HumanUserGatewayInterface::class),
            $container->get(PasswordResetGatewayInterface::class),
            $mail,
        );
        $token = '';
        $link = static function (string $new) use (&$token): string {
            $token = $new;

            return 'https://crm.ejemplo.cl/password/reset/' . $new;
        };

        $recovery->request('nadie@example.com', $link, 'Asunto', 'Texto');
        self::assertSame([], $mail->texts);

        $recovery->request('camila@example.com', $link, 'Asunto', 'Texto');
        $recovery->request('camila@example.com', $link, 'Asunto', 'Texto');
        self::assertCount(1, $mail->texts);

        self::assertSame('password_length', $recovery->reset($token, 'corta'));
        self::assertSame('done', $recovery->reset($token, 'una-clave-nueva'));
        self::assertSame('expired', $recovery->reset($token, 'otra-clave-nueva'));
        $hash = (string) $this->connection->fetchOne("SELECT password_hash FROM xplaya_user WHERE id = 'user-camila'");
        self::assertTrue(password_verify('una-clave-nueva', $hash));
    }
}
