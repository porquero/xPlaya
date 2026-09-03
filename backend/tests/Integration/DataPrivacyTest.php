<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataPrivacyInterface;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Exception\DataPrivacyNotAllowedException;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;

/**
 * View and anonymize personal data (docs/08 §2). Every assertion here
 * pins an explicit product/legal decision Cristian made, not a default
 * picked unprompted: Ley 21.719 (Chile) -> anonymization, never a real
 * DELETE; every operation is audited with who and when; and the
 * asymmetric composition rule from EspoCRM's own documented behaviour -
 * view is gated ONLY by the `dataPrivacy` role permission, anonymize
 * additionally respects ordinary field-edit permission, per field,
 * skipping rather than failing.
 */
final class DataPrivacyTest extends KernelTestCase
{
    private DataPrivacyInterface $dataPrivacy;
    private Connection $connection;

    private UserContext $gabriela; // Finance Analyst - ZERO role_permission rows for Contact at all
    private UserContext $matias;   // Sales Rep - team-scoped create/read/edit on Contact
    private UserContext $camila;   // Administrator - dataPrivacy already 'yes' in the seed, full CRUD on User

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataPrivacy = $container->get(DataPrivacyInterface::class);

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            // See DataAccessTest::reloadFixtures() for why this strips
            // from '--' to end of line anywhere, not just whole-comment
            // lines: an inline comment's own semicolon can otherwise cut
            // a statement in half under a naive split on ';'.
            $sql = preg_replace('/--.*$/m', '', (string) file_get_contents($database . '/' . $file)) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }

        $this->gabriela = new UserContext('user-gabriela-finance', ['role-finance'], [], UserType::Regular);
        $this->matias = new UserContext('user-matias', ['role-sales-rep'], ['team-sales'], UserType::Regular);
        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    public function test_without_data_privacy_permission_view_is_denied(): void
    {
        // role-finance never mentions dataPrivacy - not set grants nothing,
        // same rule as every other global permission (docs/09).
        $this->expectException(DataPrivacyNotAllowedException::class);
        $this->dataPrivacy->viewPersonalData('Contact', 'cont-javiera', $this->gabriela);
    }

    public function test_without_data_privacy_permission_anonymize_is_also_denied(): void
    {
        $this->expectException(DataPrivacyNotAllowedException::class);
        $this->dataPrivacy->anonymizePersonalData('Contact', 'cont-javiera', $this->matias);
    }

    public function test_view_requires_only_data_privacy_and_bypasses_row_and_field_acl(): void
    {
        // Finance Analyst has NO role_permission row for Contact at all -
        // not even team-scoped read (seed_demo.sql only grants it Account
        // and Task reads). Granting dataPrivacy is the only thing that
        // opens this door, which is exactly the point of this axis: it
        // answers a subject-access request for ANY record.
        $this->grantDataPrivacy('role-finance');

        $payload = $this->dataPrivacy->viewPersonalData('Contact', 'cont-javiera', $this->gabriela);

        self::assertSame([
            'firstName' => 'Javiera',
            'lastName' => 'Munoz',
            'email' => 'javiera.munoz@andessur.example.com',
            'phone' => '+56 9 1111 1111',
        ], $payload);

        $log = $this->connection->fetchAssociative(
            'SELECT * FROM xplaya_data_privacy_log WHERE entity_type = ? AND entity_id = ? AND action = ?',
            ['Contact', 'cont-javiera', 'view'],
        );
        self::assertNotFalse($log);
        self::assertSame('user-gabriela-finance', $log['user_id']);
        self::assertSame('firstName,lastName,email,phone', $log['fields']);
    }

    public function test_view_of_a_nonexistent_record_is_access_denied_not_data_privacy_denied(): void
    {
        // Order matters: the permission gate is checked first (it did open
        // here), so a missing row surfaces as the SAME exception an
        // ordinary read would use - never a hint that "it exists but you
        // still can't see it" (ID-enumeration prevention, docs/03).
        $this->grantDataPrivacy('role-finance');

        $this->expectException(AccessDeniedException::class);
        $this->dataPrivacy->viewPersonalData('Contact', 'cont-does-not-exist', $this->gabriela);
    }

    public function test_anonymize_skips_fields_without_edit_permission_instead_of_failing(): void
    {
        $this->grantDataPrivacy('role-sales-rep');

        // Take edit away from ONE personal field, leaving the entity-level
        // edit grant - and every other personal field - intact. This is
        // the exact composition docs/08 §2 describes, mirroring EspoCRM's
        // own documented behaviour ("it's possible to erase certain fields
        // if the User has edit access").
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission_field (role_id, entity_type, field, can_read, can_edit)
             VALUES ('role-sales-rep', 'Contact', 'email', 1, 0)",
        );

        $result = $this->dataPrivacy->anonymizePersonalData('Contact', 'cont-javiera', $this->matias);

        sort($result['anonymized']);
        sort($result['skipped']);
        self::assertSame(['firstName', 'lastName', 'phone'], $result['anonymized']);
        self::assertSame(['email'], $result['skipped']);

        $row = $this->connection->fetchAssociative(
            'SELECT first_name, last_name, email, phone FROM xplaya_contact WHERE id = ?',
            ['cont-javiera'],
        );
        self::assertSame('[Anonymized:cont-javiera]', $row['first_name']);
        self::assertSame('[Anonymized:cont-javiera]', $row['last_name']);
        self::assertSame('javiera.munoz@andessur.example.com', $row['email']); // skipped, never touched
        self::assertNull($row['phone']); // nullable field -> null, not a placeholder

        $log = $this->connection->fetchAssociative(
            'SELECT * FROM xplaya_data_privacy_log WHERE entity_type = ? AND entity_id = ? AND action = ?',
            ['Contact', 'cont-javiera', 'anonymize'],
        );
        self::assertNotFalse($log);
        self::assertSame('user-matias', $log['user_id']);

        $loggedFields = explode(',', $log['fields']);
        sort($loggedFields);
        self::assertSame(['firstName', 'lastName', 'phone'], $loggedFields);
    }

    public function test_anonymize_does_not_write_at_all_when_every_field_is_skipped(): void
    {
        $this->grantDataPrivacy('role-sales-rep');

        // Deny edit on every one of Contact's personal fields.
        foreach (['firstName', 'lastName', 'email', 'phone'] as $field) {
            $this->connection->executeStatement(
                "INSERT INTO xplaya_role_permission_field (role_id, entity_type, field, can_read, can_edit)
                 VALUES ('role-sales-rep', 'Contact', ?, 1, 0)",
                [$field],
            );
        }

        $result = $this->dataPrivacy->anonymizePersonalData('Contact', 'cont-javiera', $this->matias);

        self::assertSame([], $result['anonymized']);
        sort($result['skipped']);
        self::assertSame(['email', 'firstName', 'lastName', 'phone'], $result['skipped']);

        $row = $this->connection->fetchAssociative(
            'SELECT first_name, last_name, email, phone FROM xplaya_contact WHERE id = ?',
            ['cont-javiera'],
        );
        self::assertSame('Javiera', $row['first_name']);
        self::assertSame('javiera.munoz@andessur.example.com', $row['email']);

        // Still logged, with an empty field list - the audit trail records
        // that the operation was attempted, even though nothing changed.
        $log = $this->connection->fetchAssociative(
            'SELECT * FROM xplaya_data_privacy_log WHERE entity_type = ? AND entity_id = ? AND action = ?',
            ['Contact', 'cont-javiera', 'anonymize'],
        );
        self::assertNotFalse($log);
        self::assertSame('', $log['fields']);
    }

    public function test_anonymize_embeds_the_id_to_avoid_a_unique_constraint_collision(): void
    {
        // xplaya_user.email is UNIQUE and NOT NULL - a single fixed
        // placeholder would collide the second time a user is anonymized.
        $this->grantDataPrivacy('role-admin');

        $this->dataPrivacy->anonymizePersonalData('User', 'user-matias', $this->camila);
        $this->dataPrivacy->anonymizePersonalData('User', 'user-rocio', $this->camila);

        $matias = $this->connection->fetchAssociative('SELECT name, email FROM xplaya_user WHERE id = ?', ['user-matias']);
        $rocio = $this->connection->fetchAssociative('SELECT name, email FROM xplaya_user WHERE id = ?', ['user-rocio']);

        self::assertSame('[Anonymized:user-matias]', $matias['name']);
        self::assertSame('[Anonymized:user-matias]', $matias['email']);
        self::assertSame('[Anonymized:user-rocio]', $rocio['name']);
        self::assertSame('[Anonymized:user-rocio]', $rocio['email']);
        self::assertNotSame($matias['email'], $rocio['email']);
    }

    private function grantDataPrivacy(string $roleId): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission_global (role_id, permission, value)
             VALUES (?, 'dataPrivacy', 'yes')
             ON DUPLICATE KEY UPDATE value = 'yes'",
            [$roleId],
        );
    }
}
