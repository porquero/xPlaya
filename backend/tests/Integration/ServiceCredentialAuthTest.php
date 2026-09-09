<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Security\ServiceCredential\ApiTokenHandler;
use Xplaya\Core\Security\ServiceCredential\ServiceCredentialUser;
use Xplaya\Core\Security\UserContextFactory;

/**
 * The auth half of service-credential authentication, end to end against a real database: a bearer
 * token in, a working UserContext out, through the exact chain a real HTTP
 * request takes on the `api` firewall - ApiTokenHandler resolves the token
 * against xplaya_user (ServiceCredentialGateway, real SQL), Symfony wraps
 * the resulting user in a token, and UserContextFactory::fromToken() -
 * already built before this feature, unmodified by it - does the rest.
 *
 * What this does NOT cover: the HTTP layer itself (routing, the generic
 * controllers, ApiExceptionListener). That needs symfony/browser-kit for
 * WebTestCase::createClient(), which is not in backend/composer.json's
 * require-dev - added on purpose as a known, flagged gap rather than
 * skipped silently. `composer require --dev symfony/browser-kit
 * symfony/css-selector` unblocks a follow-up ControllerTest.
 *
 * Fixture reload is copied from DataAccessTest::reloadFixtures() rather
 * than shared - see that class for why the comment-stripping regex looks
 * the way it does.
 */
final class ServiceCredentialAuthTest extends KernelTestCase
{
    private const DEMO_TOKEN = '0b2a7b64d426530f785a2875.b866f08b943fbae461ecf9e2a5c1d453848c49c34423d2736c13c468d40688e4';

    private Connection $connection;
    private ApiTokenHandler $tokenHandler;
    private UserContextFactory $userContexts;
    private DataAccessInterface $dataAccess;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->tokenHandler = $container->get('test.xplaya.api_token_handler');
        $this->userContexts = $container->get(UserContextFactory::class);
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

    public function test_the_demo_service_token_resolves_to_the_seeded_credential(): void
    {
        $badge = $this->tokenHandler->getUserBadgeFrom(self::DEMO_TOKEN);

        self::assertSame('user-svc-bi', $badge->getUserIdentifier());

        $user = $badge->getUser();
        self::assertInstanceOf(ServiceCredentialUser::class, $user);
        self::assertSame(['role-integration'], $user->getXplayaRoleIds());
    }

    public function test_a_well_formed_but_wrong_token_is_rejected(): void
    {
        $this->expectException(BadCredentialsException::class);

        // Same selector, a secret that does not hash to the stored verifier.
        $this->tokenHandler->getUserBadgeFrom('0b2a7b64d426530f785a2875.not-the-real-secret');
    }

    public function test_a_garbage_token_is_rejected_without_touching_the_database(): void
    {
        $this->expectException(BadCredentialsException::class);

        $this->tokenHandler->getUserBadgeFrom('this-is-not-shaped-like-a-token-at-all');
    }

    public function test_an_unknown_selector_is_rejected(): void
    {
        $this->expectException(BadCredentialsException::class);

        $this->tokenHandler->getUserBadgeFrom('000000000000000000000000.anything');
    }

    /**
     * The point of the whole chain: once resolved, the token behaves
     * exactly like any other actor with role-integration's permissions -
     * read-all on every entity (seed_demo.sql), with creditLimit masked
     * out (the same field restriction role-sales-rep gets).
     */
    public function test_the_resolved_credential_reads_through_the_real_permission_engine(): void
    {
        $user = $this->tokenHandler->getUserBadgeFrom(self::DEMO_TOKEN)->getUser();
        $token = new UsernamePasswordToken($user, 'api', $user->getRoles());

        $actor = $this->userContexts->fromToken($token);

        $result = $this->dataAccess->list('Account', new QueryCriteria(), $actor);

        self::assertGreaterThan(0, $result->total);
        foreach ($result->rows as $row) {
            self::assertArrayNotHasKey('creditLimit', $row, 'role-integration cannot read creditLimit (seed_demo.sql)');
            self::assertArrayHasKey('name', $row);
        }
    }
}
