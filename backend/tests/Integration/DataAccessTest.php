<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Exception\FieldNotAllowedException;
use Xplaya\Core\Access\Exception\TeamOutOfScopeException;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Query\AggregateCriteria;
use Xplaya\Core\Access\Query\AggregateMeasure;
use Xplaya\Core\Access\Query\DateGranularity;
use Xplaya\Core\Access\Query\MeasureFunction;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Permission\UserType;

/**
 * DataAccess end to end, through the real container and a real database.
 * These same scenarios were run against MariaDB while the class was being
 * written - this is that verification made repeatable here.
 *
 * The database is reloaded from database/schema.sql + seed_demo.sql before
 * each test: these tests write, and a test that only passes on a pristine
 * database is a test that will lie to you on the second run.
 */
final class DataAccessTest extends KernelTestCase
{
    private DataAccessInterface $dataAccess;
    private Connection $connection;

    private UserContext $matias;   // Sales Rep, team-sales
    private UserContext $rocio;    // Sales Rep + Account Manager, two teams
    private UserContext $ignacio;  // Finance Analyst, read-all on Account
    private UserContext $camila;   // Administrator, all on everything

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);

        $this->reloadFixtures();

        $this->matias  = new UserContext('user-matias',  ['role-sales-rep'], ['team-sales'], UserType::Regular);
        $this->rocio   = new UserContext('user-rocio',   ['role-sales-rep', 'role-acct-mgr'], ['team-sales', 'team-actmgmt'], UserType::Regular);
        $this->ignacio = new UserContext('user-ignacio', ['role-finance'], ['team-finance'], UserType::Regular);
        $this->camila  = new UserContext('user-camila',  ['role-admin'], [], UserType::Regular);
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

            // Strip SQL comments before splitting: a naive split on ';'
            // does not know a comment from real SQL, so a semicolon
            // inside an INLINE comment (not just a whole comment line)
            // would otherwise cut a CREATE TABLE in half. Found live: the
            // 'password_hash ... -- reserved; auth is not built...' line
            // in schema.sql broke exactly this way the first time this
            // suite ran against a freshly created database.
            $sql = preg_replace('/--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
    }

    public function test_find_masks_a_sensitive_field_per_row_and_per_role(): void
    {
        $forMatias = $this->dataAccess->find('Account', 'acct-andes-sur', $this->matias);
        self::assertNotNull($forMatias);

        // Absent, not null: "you may not see this" and "this is empty" are
        // different facts.
        self::assertArrayNotHasKey('creditLimit', $forMatias);
        self::assertSame('Constructora Andes Sur SpA', $forMatias['name']);
        self::assertArrayHasKey('createdAt', $forMatias, 'system fields are always returned');

        // Same row, same moment, a second role: now it is visible.
        $forRocio = $this->dataAccess->find('Account', 'acct-andes-sur', $this->rocio);
        self::assertSame('15000000.00', $forRocio['creditLimit'], 'money stays a string, never a float');
    }

    public function test_a_record_outside_the_scope_is_indistinguishable_from_one_that_does_not_exist(): void
    {
        self::assertNull($this->dataAccess->find('Account', 'no-such-id', $this->camila));
    }

    public function test_no_permission_at_all_refuses_before_touching_the_database(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->dataAccess->list('Contact', new QueryCriteria(), $this->ignacio);
    }

    public function test_filtering_by_an_unreadable_field_is_refused_as_a_side_channel(): void
    {
        $this->expectException(FieldNotAllowedException::class);
        $this->dataAccess->list('Account', new QueryCriteria(filters: ['creditLimit' => 1]), $this->matias);
    }

    public function test_a_list_of_values_in_a_filter_means_one_of_them(): void
    {
        $one = $this->dataAccess->list('Account', new QueryCriteria(filters: ['name' => 'Constructora Andes Sur SpA']), $this->camila);
        self::assertSame(1, $one->total);

        $oneOf = $this->dataAccess->list('Account', new QueryCriteria(filters: ['name' => ['Constructora Andes Sur SpA', 'No existe']]), $this->camila);
        self::assertSame(1, $oneOf->total);
        self::assertSame($one->rows[0]['id'], $oneOf->rows[0]['id']);

        $none = $this->dataAccess->list('Account', new QueryCriteria(filters: ['name' => ['No existe', 'Tampoco']]), $this->camila);
        self::assertSame(0, $none->total);

        $all = $this->dataAccess->list('Account', new QueryCriteria(), $this->camila)->total;
        $both = $this->dataAccess->list('Account', new QueryCriteria(filters: ['name' => array_column($this->dataAccess->list('Account', new QueryCriteria(), $this->camila)->rows, 'name')]), $this->camila);
        self::assertSame($all, $both->total);
    }

    public function test_an_empty_list_in_a_filter_matches_nothing_never_everything(): void
    {
        $result = $this->dataAccess->list('Account', new QueryCriteria(filters: ['name' => []]), $this->camila);

        self::assertSame(0, $result->total);
        self::assertSame([], $result->rows);
    }

    public function test_a_list_filter_on_an_unreadable_field_is_still_refused(): void
    {
        $this->expectException(FieldNotAllowedException::class);
        $this->dataAccess->list('Account', new QueryCriteria(filters: ['creditLimit' => [1, 2]]), $this->matias);
    }

    private function insertAccount(string $id, string $industry, ?string $createdAt = null, ?string $creditLimit = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO xplaya_account (id, name, industry, credit_limit, created_by_id, created_at) VALUES (?, ?, ?, ?, ?, COALESCE(?, NOW()))',
            [$id, 'Cuenta ' . $id, $industry, $creditLimit, 'user-camila', $createdAt],
        );
    }

    public function test_aggregate_counts_per_group_and_totals_over_everything(): void
    {
        $this->insertAccount('acct-x1', 'Retail');

        $result = $this->dataAccess->aggregate('Account', new AggregateCriteria(
            measures: [new AggregateMeasure('n', MeasureFunction::Count)],
            groupBy: 'industry',
        ), $this->camila);

        $byGroup = [];
        foreach ($result->rows as $row) {
            $byGroup[$row->group] = $row->values['n'];
        }

        self::assertSame(['Retail' => 2.0, 'Construction' => 1.0], $byGroup);
        self::assertSame(['Retail', 'Construction'], array_map(static fn ($r) => $r->group, $result->rows), 'biggest group first');
        self::assertSame(3.0, $result->totals['n']);
    }

    public function test_aggregate_without_grouping_returns_a_single_row_with_the_totals(): void
    {
        $result = $this->dataAccess->aggregate('Account', new AggregateCriteria(
            measures: [new AggregateMeasure('n', MeasureFunction::Count)],
        ), $this->camila);

        self::assertCount(1, $result->rows);
        self::assertNull($result->rows[0]->group);
        self::assertSame(2.0, $result->rows[0]->values['n']);
        self::assertSame($result->rows[0]->values, $result->totals);
    }

    public function test_aggregate_only_counts_what_the_actors_scope_reaches(): void
    {
        // Belongs to no team: matias (team scope) must not count it.
        $this->insertAccount('acct-sin-equipo', 'Retail');

        $criteria = new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count)]);

        self::assertSame(3.0, $this->dataAccess->aggregate('Account', $criteria, $this->camila)->totals['n']);
        self::assertSame(2.0, $this->dataAccess->aggregate('Account', $criteria, $this->matias)->totals['n']);
    }

    public function test_aggregate_refuses_a_field_the_actor_cannot_read(): void
    {
        foreach ([
            new AggregateCriteria(measures: [new AggregateMeasure('s', MeasureFunction::Sum, 'creditLimit')]),
            new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count)], groupBy: 'creditLimit'),
            new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count)], filters: ['creditLimit' => 1]),
            new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count, filters: ['creditLimit' => 1])]),
        ] as $criteria) {
            try {
                $this->dataAccess->aggregate('Account', $criteria, $this->matias);
                self::fail('A masked field must never be measured, grouped or filtered.');
            } catch (FieldNotAllowedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_aggregate_sums_and_averages_a_numeric_field(): void
    {
        $this->insertAccount('acct-x1', 'Construction', null, '5000000.00');

        $result = $this->dataAccess->aggregate('Account', new AggregateCriteria(
            measures: [
                new AggregateMeasure('total', MeasureFunction::Sum, 'creditLimit'),
                new AggregateMeasure('media', MeasureFunction::Avg, 'creditLimit'),
            ],
            groupBy: 'industry',
        ), $this->ignacio);

        $construction = null;
        foreach ($result->rows as $row) {
            if ($row->group === 'Construction') {
                $construction = $row;
            }
        }

        self::assertNotNull($construction);
        self::assertSame(20000000.0, $construction->values['total']);
        self::assertSame(10000000.0, $construction->values['media']);
        self::assertSame(20000000.0, $result->totals['total']);
    }

    public function test_aggregate_ratio_divides_two_filtered_counts(): void
    {
        $result = $this->dataAccess->aggregate('Account', new AggregateCriteria(
            measures: [new AggregateMeasure('retail', MeasureFunction::Ratio, filters: ['industry' => 'Retail'])],
        ), $this->camila);

        self::assertSame(0.5, $result->totals['retail']);

        // A denominator with nothing in it is "no data", never zero or an error.
        $none = $this->dataAccess->aggregate('Account', new AggregateCriteria(
            measures: [new AggregateMeasure('x', MeasureFunction::Ratio, filters: ['industry' => 'Retail'], denominatorFilters: ['industry' => 'Nada'])],
        ), $this->camila);

        self::assertNull($none->totals['x']);
    }

    public function test_aggregate_counts_only_the_records_matching_a_measures_own_filter(): void
    {
        $result = $this->dataAccess->aggregate('Account', new AggregateCriteria(
            measures: [
                new AggregateMeasure('todas', MeasureFunction::Count),
                new AggregateMeasure('listas', MeasureFunction::Count, filters: ['industry' => ['Retail', 'Banca']]),
            ],
        ), $this->camila);

        self::assertSame(2.0, $result->totals['todas']);
        self::assertSame(1.0, $result->totals['listas']);
    }

    public function test_aggregate_groups_a_date_by_month_in_time_order_with_a_series(): void
    {
        $this->insertAccount('acct-m1', 'Retail', '2026-01-10 10:00:00');
        $this->insertAccount('acct-m2', 'Retail', '2026-01-20 10:00:00');
        $this->insertAccount('acct-m3', 'Construction', '2026-02-05 10:00:00');
        $this->connection->executeStatement("UPDATE xplaya_account SET created_at = '2025-12-01 00:00:00' WHERE id IN ('acct-andes-sur', 'acct-el-pilar')");

        $result = $this->dataAccess->aggregate('Account', new AggregateCriteria(
            measures: [new AggregateMeasure('n', MeasureFunction::Count)],
            groupBy: 'createdAt',
            groupGranularity: DateGranularity::Month,
            seriesBy: 'industry',
        ), $this->camila);

        $cells = [];
        foreach ($result->rows as $row) {
            $cells[] = [$row->group, $row->series, $row->values['n']];
        }

        self::assertSame([
            ['2025-12', 'Construction', 1.0],
            ['2025-12', 'Retail', 1.0],
            ['2026-01', 'Retail', 2.0],
            ['2026-02', 'Construction', 1.0],
        ], $cells);
    }

    public function test_aggregate_limits_the_period_to_inclusive_days(): void
    {
        $this->insertAccount('acct-p1', 'Retail', '2026-03-01 00:00:00');
        $this->insertAccount('acct-p2', 'Retail', '2026-03-31 23:59:59');
        $this->insertAccount('acct-p3', 'Retail', '2026-04-01 00:00:00');

        $result = $this->dataAccess->aggregate('Account', new AggregateCriteria(
            measures: [new AggregateMeasure('n', MeasureFunction::Count)],
            periodField: 'createdAt',
            periodFrom: '2026-03-01',
            periodTo: '2026-03-31',
        ), $this->camila);

        self::assertSame(2.0, $result->totals['n']);
    }

    public function test_aggregate_gathers_the_groups_beyond_the_cap_into_others(): void
    {
        foreach (['A', 'B', 'C', 'D'] as $i => $industry) {
            for ($n = 0; $n <= $i; $n++) {
                $this->insertAccount("acct-{$industry}{$n}", $industry);
            }
        }
        // D:4, C:3, B:2, A:1 plus the two seeded accounts (1 each).

        $result = $this->dataAccess->aggregate('Account', new AggregateCriteria(
            measures: [new AggregateMeasure('n', MeasureFunction::Count)],
            groupBy: 'industry',
            maxGroups: 2,
        ), $this->camila);

        self::assertCount(3, $result->rows);
        self::assertSame(['D', 'C'], [$result->rows[0]->group, $result->rows[1]->group]);
        self::assertTrue($result->rows[2]->isOthers);
        self::assertNull($result->rows[2]->group);
        self::assertSame(5.0, $result->rows[2]->values['n']);
        self::assertSame(12.0, $result->totals['n']);
    }

    public function test_aggregate_rejects_a_malformed_criteria(): void
    {
        $bad = [
            'no measures' => new AggregateCriteria(measures: []),
            'sum over text' => new AggregateCriteria(measures: [new AggregateMeasure('s', MeasureFunction::Sum, 'name')]),
            'sum without field' => new AggregateCriteria(measures: [new AggregateMeasure('s', MeasureFunction::Sum)]),
            'date group without granularity' => new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count)], groupBy: 'createdAt'),
            'granularity on a non-date' => new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count)], groupBy: 'industry', groupGranularity: DateGranularity::Month),
            'period on a non-date' => new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count)], periodField: 'name'),
            'repeated alias' => new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count), new AggregateMeasure('n', MeasureFunction::Count)]),
            'bad period day' => new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count)], periodField: 'createdAt', periodFrom: 'ayer'),
        ];

        foreach ($bad as $label => $criteria) {
            try {
                $this->dataAccess->aggregate('Account', $criteria, $this->camila);
                self::fail("Expected a rejection: {$label}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * DataAccess::buildSearchColumns() usaba una lista fija ('name',
     * 'description', 'firstName', 'lastName') para CUALQUIER entidad -
     * 'Label' (labelKey/locale/label) no tiene ninguno de esos cuatro, así
     * que un término de búsqueda contra /entities/Label se descartaba en
     * silencio: nunca comparaba contra ninguna columna real, y devolvía
     * todo sin filtrar (parecía "no encontrar nada" o "ignorar el
     * término", nunca un error). Ahora es EntityMeta::$searchFields,
     * declarado por cada EntityDefinition (LabelDefinition::searchFields()
     * devuelve ['labelKey', 'label']) - este test prueba el caso real que
     * lo disparó: buscar "Onda" debe encontrar la fila cuyo `label` la
     * contiene, sin devolver la que no.
     */
    public function test_list_searches_an_entitys_own_declared_fields_not_just_the_generic_defaults(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted)
             VALUES ('lbl-onda', 'Vendor.wave', 'es_ES', 'Onda de calor', NOW(), NOW(), 0)",
        );
        $this->connection->executeStatement(
            "INSERT INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted)
             VALUES ('lbl-otro', 'Vendor.otro', 'es_ES', 'Otro texto', NOW(), NOW(), 0)",
        );

        $result = $this->dataAccess->list('Label', new QueryCriteria(search: 'Onda de'), $this->camila);

        self::assertSame(1, $result->total);
        self::assertSame('Onda de calor', $result->rows[0]['label']);
    }

    /**
     * El termino tambien debe comparar contra `labelKey` - el otro campo
     * que LabelDefinition declara buscable, util para encontrar una fila a
     * partir de la clave exacta ('Vendor.taxId') sin conocer el texto.
     */
    public function test_list_search_on_label_also_matches_the_label_key(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted)
             VALUES ('lbl-taxid', 'Vendor.taxId', 'es_ES', 'CUIT', NOW(), NOW(), 0)",
        );

        $result = $this->dataAccess->list('Label', new QueryCriteria(search: 'Vendor.taxId'), $this->camila);

        self::assertSame(1, $result->total);
        self::assertSame('CUIT', $result->rows[0]['label']);
    }

    public function test_create_inherits_owner_and_teams_from_the_actor(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'Nueva cuenta', 'industry' => 'Testing'], $this->matias);

        self::assertSame(17, strlen($id), 'application-generated id, never AUTO_INCREMENT');

        $row = $this->connection->fetchAssociative('SELECT * FROM xplaya_account WHERE id = ?', [$id]);
        self::assertSame('user-matias', $row['created_by_id']);
        self::assertSame('user-matias', $row['assigned_user_id']);

        $teams = $this->connection->fetchFirstColumn(
            'SELECT team_id FROM xplaya_entity_team WHERE entity_type = ? AND entity_id = ? AND deleted = 0',
            ['Account', $id],
        );
        self::assertSame(['team-sales'], $teams);
    }

    public function test_audit_fields_cannot_be_forged_even_by_an_administrator(): void
    {
        $this->expectException(FieldNotAllowedException::class);
        $this->dataAccess->create('Account', ['name' => 'X', 'createdById' => 'user-matias'], $this->camila);
    }

    public function test_team_scope_limits_which_teams_a_record_can_be_handed_to(): void
    {
        $this->expectException(TeamOutOfScopeException::class);
        $this->dataAccess->create('Account', ['name' => 'X', 'teams' => ['team-finance']], $this->matias);
    }

    public function test_all_scope_may_assign_any_team(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'De admin', 'teams' => ['team-finance']], $this->camila);

        self::assertSame(['team-finance'], $this->connection->fetchFirstColumn(
            'SELECT team_id FROM xplaya_entity_team WHERE entity_type = ? AND entity_id = ? AND deleted = 0',
            ['Account', $id],
        ));
    }

    public function test_one_forbidden_field_rejects_the_whole_update(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'Intacta'], $this->matias);

        try {
            $this->dataAccess->update('Account', $id, ['name' => 'Cambiada', 'creditLimit' => 1], $this->matias);
            self::fail('expected FieldNotAllowedException');
        } catch (FieldNotAllowedException) {
            // The allowed half must not have been written either.
            self::assertSame('Intacta', $this->connection->fetchOne('SELECT name FROM xplaya_account WHERE id = ?', [$id]));
        }
    }

    public function test_an_update_that_says_nothing_about_teams_leaves_them_alone(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'Con equipo'], $this->matias);
        $this->dataAccess->update('Account', $id, ['industry' => 'Otra'], $this->matias);

        self::assertSame(['team-sales'], $this->connection->fetchFirstColumn(
            'SELECT team_id FROM xplaya_entity_team WHERE entity_type = ? AND entity_id = ? AND deleted = 0',
            ['Account', $id],
        ));
    }

    public function test_relinking_a_team_updates_the_tombstone_instead_of_inserting(): void
    {
        // The unique key does not include `deleted`, so a blind INSERT on a
        // previously unlinked pair would collide.
        $id = $this->dataAccess->create('Account', ['name' => 'Relink'], $this->rocio);
        $this->dataAccess->update('Account', $id, ['teams' => ['team-actmgmt']], $this->rocio);
        $this->dataAccess->update('Account', $id, ['teams' => ['team-sales', 'team-actmgmt']], $this->rocio);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT team_id, deleted FROM xplaya_entity_team WHERE entity_type = ? AND entity_id = ?',
            ['Account', $id],
        );

        self::assertCount(2, $rows, 'no duplicate rows: the relink was an UPDATE');
        self::assertSame(0, array_sum(array_column($rows, 'deleted')), 'both links active');
    }

    public function test_read_all_does_not_imply_edit(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->dataAccess->update('Account', 'acct-andes-sur', ['name' => 'nope'], $this->ignacio);
    }

    public function test_delete_is_logical_and_needs_its_own_permission(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'A borrar'], $this->rocio);

        try {
            $this->dataAccess->delete('Account', $id, $this->matias);
            self::fail('Sales Rep has no delete permission');
        } catch (AccessDeniedException) {
        }

        $this->dataAccess->delete('Account', $id, $this->rocio);

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT deleted FROM xplaya_account WHERE id = ?', [$id]));
        self::assertNull($this->dataAccess->find('Account', $id, $this->rocio));
    }

    /**
     * B003: canEditAny()/isDeletable() son lo que ahora oculta "Editar"/
     * "Eliminar" en la UI en vez de dejar que el actor se entere recien al
     * enviar.
     */
    public function test_can_edit_any_is_true_when_the_role_has_some_edit_access(): void
    {
        // Sales Rep tiene 'edit' de alcance team sobre Account
        // (test_editable_field_names_excludes_a_field_this_role_may_not_edit
        // ya prueba que matias puede editar 'acct-andes-sur' en concreto).
        self::assertTrue($this->dataAccess->canEditAny('Account', $this->matias));
    }

    public function test_can_edit_any_is_false_with_no_edit_access_at_all(): void
    {
        // Finance Analyst tiene read-all pero cero permiso de edición sobre
        // Account (test_read_all_does_not_imply_edit arriba).
        self::assertFalse($this->dataAccess->canEditAny('Account', $this->ignacio));
    }

    /**
     * B031: mismo gate que canEditAny(), para Delete - lo que oculta la
     * columna de casillas y la acción masiva "Eliminar" en la lista
     * cuando este rol no tiene NINGÚN acceso de borrado a la entidad.
     */
    public function test_can_delete_any_is_true_when_the_role_has_some_delete_access(): void
    {
        // Account Manager (uno de los dos roles de rocio) sí tiene 'delete'
        // sobre Account - test_delete_is_logical_and_needs_its_own_permission
        // ya prueba que rocio puede borrar un registro concreto.
        self::assertTrue($this->dataAccess->canDeleteAny('Account', $this->rocio));
    }

    public function test_neighbours_follow_the_list_order_and_stop_at_the_ends(): void
    {
        $first = $this->dataAccess->create('Account', ['name' => 'Primera'], $this->camila);
        $second = $this->dataAccess->create('Account', ['name' => 'Segunda'], $this->camila);
        $third = $this->dataAccess->create('Account', ['name' => 'Tercera'], $this->camila);
        // Mismo created_at para los tres: el id desempata, igual que el listado.
        $this->connection->executeStatement("UPDATE xplaya_account SET created_at = '2030-01-01 00:00:00' WHERE id IN (?, ?, ?)", [$first, $second, $third]);

        $listed = array_map(
            static fn (array $r): string => $r['id'],
            $this->dataAccess->list('Account', new QueryCriteria(filters: [], limit: 200), $this->camila)->rows,
        );
        // Los tres ids son aleatorios: el del medio del listado es el que importa.
        $pos = 1;
        self::assertGreaterThanOrEqual(3, count($listed));

        $middle = $this->dataAccess->neighbours('Account', $listed[$pos], $this->camila);
        self::assertSame($listed[$pos - 1], $middle['previous']);
        self::assertSame($listed[$pos + 1], $middle['next']);

        $top = $this->dataAccess->neighbours('Account', $listed[0], $this->camila);
        self::assertNull($top['previous']);
        $bottom = $this->dataAccess->neighbours('Account', $listed[count($listed) - 1], $this->camila);
        self::assertNull($bottom['next']);
    }

    public function test_can_delete_any_is_false_with_no_delete_access_at_all(): void
    {
        // Sales Rep (matias) no tiene permiso de borrado sobre Account -
        // mismo par actor/entidad que test_delete_is_logical_and_needs_its_own_permission.
        self::assertFalse($this->dataAccess->canDeleteAny('Account', $this->matias));
    }

    /**
     * B031 (borrado masivo): EntityBulkDeletePageController borra id por
     * id, atrapando AccessException de cada uno por separado y
     * SIGUIENDO con el resto del lote - nunca aborta todo el lote por un
     * solo id fuera de alcance. Reproducido acá con el mismo bucle,
     * porque este proyecto no tiene tests de controlador (ver el
     * docblock de la clase) - lo que de verdad hace falta probar es que
     * DataAccess::delete() sigue evaluando permiso FILA POR FILA dentro
     * de un lote, no una sola vez para todo el lote.
     */
    public function test_deleting_multiple_ids_continues_past_a_denied_one_instead_of_stopping(): void
    {
        $ownTeamId = $this->dataAccess->create('Account', ['name' => 'Del equipo de rocio'], $this->rocio);
        $otherTeamId = $this->dataAccess->create(
            'Account',
            ['name' => 'De otro equipo', 'teams' => ['team-finance']],
            $this->camila,
        );

        $deleted = 0;
        $failed = 0;
        foreach ([$ownTeamId, $otherTeamId] as $id) {
            try {
                $this->dataAccess->delete('Account', $id, $this->rocio);
                ++$deleted;
            } catch (AccessDeniedException) {
                ++$failed;
            }
        }

        self::assertSame(1, $deleted);
        self::assertSame(1, $failed);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT deleted FROM xplaya_account WHERE id = ?', [$ownTeamId]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT deleted FROM xplaya_account WHERE id = ?', [$otherTeamId]));
    }

    public function test_is_deletable_true_when_the_actor_can_delete_the_row(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'Para borrar'], $this->rocio);

        self::assertTrue($this->dataAccess->isDeletable('Account', $id, $this->rocio));
    }

    public function test_is_deletable_false_with_no_delete_permission(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'Para borrar'], $this->rocio);

        // Mismo par actor/entidad que test_delete_is_logical_and_needs_its_own_permission:
        // Sales Rep no tiene permiso de borrado sobre Account.
        self::assertFalse($this->dataAccess->isDeletable('Account', $id, $this->matias));
    }

    public function test_is_deletable_false_for_a_row_that_does_not_exist(): void
    {
        self::assertFalse($this->dataAccess->isDeletable('Account', 'no-such-id', $this->camila));
    }

    public function test_relate_reevaluates_the_target_acl_instead_of_inheriting_it(): void
    {
        // Ignacio can read every Account, but has no permission on Contact.
        // Navigating from a record he may read must not hand him the ones
        // he may not. 'contacts' ahora resuelve via relateViaForeignKey()
        // (Account/Contact pasaron a ser entidades de usuario, database/
        // schema.sql sección 5c) en vez de la vieja tabla puente
        // account_contact - la reevaluación de ACL sobre el target es la
        // misma lógica en los dos casos, ver DataAccess::relate().
        $this->expectException(AccessDeniedException::class);
        $this->dataAccess->relate('Account', 'acct-el-pilar', 'contacts', new QueryCriteria(), $this->ignacio);
    }

    public function test_relate_through_the_reconstructed_account_id_foreign_key(): void
    {
        // Antes ('acct-andes-sur' <-> 'contacts') pasaba por la tabla
        // puente account_contact (Muchos a Muchos) - Account dejó de
        // declarar esa relación al convertirse en entidad de usuario
        // (database/schema.sql sección 5c, "aceptar la pérdida" fue
        // decisión de Cristian). La relación se reconstruyó como HasMany
        // sobre la misma columna account_id que Contact ya tenía - Javiera
        // sigue siendo la única contact de esa cuenta, ahora por esa vía.
        $contacts = $this->dataAccess->relate('Account', 'acct-andes-sur', 'contacts', new QueryCriteria(), $this->rocio);

        self::assertCount(1, $contacts->rows);
        self::assertSame('Javiera', $contacts->rows[0]['firstName']);
    }

    public function test_relate_through_the_generic_entity_team_table(): void
    {
        // Antes probado sobre Account ('acct-andes-sur') - Account dejó de
        // declarar una relación "teams" al convertirse en entidad de
        // usuario (database/schema.sql sección 5c): el alcance 'team' en
        // sí sigue exigido igual (ScopeResolver lee entity_team por
        // supportsTeamScope, independiente de esto), pero relate('Account',
        // ..., 'teams', ...) ya no tiene una relación que resolver. 'Task'
        // (que nunca se tocó) sigue probando el mismo mecanismo genérico:
        // 'task-followup' tiene dos equipos en el fixture.
        $teams = $this->dataAccess->relate('Task', 'task-followup', 'teams', new QueryCriteria(), $this->camila);

        self::assertCount(2, $teams->rows, 'the multi-team task, via entity_team');
    }

    public function test_a_user_with_no_roles_reaches_nothing(): void
    {
        // The rule, stated plainly: an active user without roles may log in
        // and nothing else. Not an edge case - the intended answer.
        $nobody = new UserContext('user-sin-roles', [], [], UserType::Regular);

        $this->expectException(AccessDeniedException::class);
        $this->dataAccess->find('Account', 'acct-andes-sur', $nobody);
    }

    public function test_fields_are_inherited_from_the_entity_permission(): void
    {
        // THE RULE: a role granted an action on an entity reaches that
        // entity's fields. Nobody has to enumerate them - which is what
        // makes a field added later immediately usable by the roles that
        // already had the entity.
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role (id, name, is_synthetic) VALUES ('role-heredado', 'Solo permiso de entidad', 0)",
        );
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
             VALUES ('role-heredado', 'Account', 'read', 'all')",
        );

        $actor = new UserContext('user-heredado', ['role-heredado'], [], UserType::Regular);
        $record = $this->dataAccess->find('Account', 'acct-andes-sur', $actor);

        self::assertNotNull($record);
        self::assertSame('Constructora Andes Sur SpA', $record['name'], 'inherited, with no field row anywhere');
        self::assertSame('15000000.00', $record['creditLimit'], 'inherited too: no exception declared for THIS role');
    }

    public function test_an_explicit_exception_overrides_the_inheritance(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role (id, name, is_synthetic) VALUES ('role-heredado', 'Solo permiso de entidad', 0)",
        );
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
             VALUES ('role-heredado', 'Account', 'read', 'all')",
        );
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission_field (role_id, entity_type, field, can_read, can_edit)
             VALUES ('role-heredado', 'Account', 'creditLimit', 0, 0)",
        );

        $actor = new UserContext('user-heredado', ['role-heredado'], [], UserType::Regular);
        $record = $this->dataAccess->find('Account', 'acct-andes-sur', $actor);

        self::assertSame('Constructora Andes Sur SpA', $record['name'], 'the rest keeps being inherited');
        self::assertArrayNotHasKey('creditLimit', $record, 'the declared exception wins over the inheritance');
    }

    public function test_one_silent_role_grants_a_field_another_role_restricts(): void
    {
        // The consequence of merging roles permissively, and the reason a
        // restriction has to be declared on EVERY role that must not see
        // the field. Account Manager says nothing about creditLimit, so it
        // inherits it - and that grant survives Sales Rep's denial.
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role (id, name, is_synthetic) VALUES ('role-heredado', 'Solo permiso de entidad', 0)",
        );
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
             VALUES ('role-heredado', 'Account', 'read', 'all')",
        );

        $onlyRestricting = new UserContext('user-a', ['role-sales-rep'], ['team-sales'], UserType::Regular);
        self::assertArrayNotHasKey(
            'creditLimit',
            $this->dataAccess->find('Account', 'acct-andes-sur', $onlyRestricting),
        );

        $withASilentRole = new UserContext('user-b', ['role-sales-rep', 'role-heredado'], ['team-sales'], UserType::Regular);
        self::assertSame(
            '15000000.00',
            $this->dataAccess->find('Account', 'acct-andes-sur', $withASilentRole)['creditLimit'],
            'the silent role grants it back by inheritance',
        );
    }

    public function test_editable_field_names_excludes_a_field_this_role_may_not_edit(): void
    {
        // seed_demo.sql already denies role-sales-rep both can_read and
        // can_edit on Account.creditLimit - reused here rather than
        // inserting a fresh exception.
        $editable = $this->dataAccess->editableFieldNames('Account', 'acct-andes-sur', $this->matias);

        self::assertContains('name', $editable, 'inherited from the team-scoped entity permission');
        self::assertNotContains('creditLimit', $editable);
    }

    public function test_editable_field_names_is_empty_when_the_actor_cannot_edit_at_all(): void
    {
        // Finance Analyst has read-all but no edit permission on Account
        // (test_read_all_does_not_imply_edit above).
        self::assertSame([], $this->dataAccess->editableFieldNames('Account', 'acct-andes-sur', $this->ignacio));
    }

    public function test_editable_field_names_is_empty_for_a_row_that_does_not_exist(): void
    {
        self::assertSame([], $this->dataAccess->editableFieldNames('Account', 'no-such-id', $this->camila));
    }

    public function test_editable_field_names_reflects_an_explicit_field_exception(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role (id, name, is_synthetic) VALUES ('role-heredado', 'Solo permiso de entidad', 0)",
        );
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
             VALUES ('role-heredado', 'Account', 'edit', 'all')",
        );
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission_field (role_id, entity_type, field, can_read, can_edit)
             VALUES ('role-heredado', 'Account', 'industry', 1, 0)",
        );

        $actor = new UserContext('user-heredado', ['role-heredado'], [], UserType::Regular);
        $editable = $this->dataAccess->editableFieldNames('Account', 'acct-andes-sur', $actor);

        self::assertContains('name', $editable, 'no exception declared, inherited');
        self::assertNotContains('industry', $editable, 'explicit can_edit=0 exception');
    }

    public function test_creatable_field_names_excludes_a_field_this_role_may_not_edit(): void
    {
        $creatable = $this->dataAccess->creatableFieldNames('Account', $this->matias);

        self::assertContains('name', $creatable);
        self::assertNotContains('creditLimit', $creatable, 'same can_edit=0 exception applies to create too');
    }

    public function test_creatable_field_names_is_empty_with_no_create_access(): void
    {
        // Finance Analyst has no permission on Contact at all
        // (test_no_permission_at_all_refuses_before_touching_the_database above).
        self::assertSame([], $this->dataAccess->creatableFieldNames('Contact', $this->ignacio));
    }

    public function test_personal_data_marking_is_independent_from_permissions(): void
    {
        $container = self::getContainer();
        /** @var \Xplaya\Core\Access\Contract\EntityMetaProviderInterface $registry */
        $registry = $container->get(\Xplaya\Core\Access\Contract\EntityMetaProviderInterface::class);

        $personal = array_map(
            static fn ($field) => $field->logicalName,
            $registry->get('Contact')->personalDataFields(),
        );
        sort($personal);
        self::assertSame(['email', 'firstName', 'lastName', 'phone'], $personal);

        // Commercially sensitive is not the same as personal.
        self::assertSame([], $registry->get('Account')->personalDataFields());

        // And the marking does not restrict anything: whoever was granted
        // the field reads it, personal or not.
        $contact = $this->dataAccess->find('Contact', 'cont-javiera', $this->matias);
        self::assertSame('Javiera', $contact['firstName']);
    }
}
