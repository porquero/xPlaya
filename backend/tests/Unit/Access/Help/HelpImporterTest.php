<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Help;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\TransactionRunnerInterface;
use Xplaya\Core\Access\Help\HelpEntry;
use Xplaya\Core\Access\Help\HelpEntryValidator;
use Xplaya\Core\Access\Help\InvalidHelpException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Admin\Help\HelpImporter;
use Xplaya\Core\Admin\Help\HelpImportReport;
use Xplaya\Core\Infrastructure\Help\SymfonyHelpYamlCodec;

final class HelpImporterTest extends TestCase
{
    private InMemoryHelpGateway $gateway;
    private HelpImporter $importer;

    protected function setUp(): void
    {
        $this->gateway = new InMemoryHelpGateway();

        $entities = new class () implements EntityMetaProviderInterface {
            public function get(string $entityType): EntityMeta
            {
                throw new \LogicException('not needed');
            }

            public function has(string $entityType): bool
            {
                return in_array($entityType, ['Venta', 'Producto'], true);
            }

            public function all(): array
            {
                return [];
            }

            public function invalidate(): void
            {
            }
        };
        $ids = new class () implements IdGeneratorInterface {
            private int $n = 0;

            public function generate(): string
            {
                return 'help-' . ++$this->n;
            }
        };
        $transactions = new class () implements TransactionRunnerInterface {
            public function transactional(callable $operation): mixed
            {
                return $operation();
            }
        };

        $this->importer = new HelpImporter(
            $this->gateway,
            new SymfonyHelpYamlCodec(),
            new HelpEntryValidator($entities, $this->gateway),
            $ids,
            $transactions,
        );
    }

    private function file(int $version = 1, string $title = 'Registrar una venta', string $extra = ''): string
    {
        return <<<YAML
        - key: register-sale
          version: {$version}
          title: {$title}
          roles: [role-cashier]
          next: close-shift
          steps:
            - text: "Entra a **Ventas**."
              context: Venta.list
        - key: close-shift
          version: 1
          title: Cerrar el turno
          steps:
            - text: "Cierra."
              context: Venta.detail
        {$extra}
        YAML;
    }

    public function test_new_entries_are_created_as_seed_with_their_version(): void
    {
        $report = $this->importer->import($this->file());

        self::assertSame(2, $report->count(HelpImportReport::CREATED));
        $entry = $this->gateway->findByKey('register-sale');
        self::assertSame(HelpEntry::ORIGIN_SEED, $entry?->origin);
        self::assertSame(1, $entry?->seedVersion);
        self::assertSame(0, $entry?->localVersion);
    }

    public function test_running_it_twice_changes_nothing_the_second_time(): void
    {
        $this->importer->import($this->file());
        $saves = $this->gateway->saves;

        $report = $this->importer->import($this->file());

        self::assertSame(2, $report->count(HelpImportReport::UNCHANGED));
        self::assertSame($saves, $this->gateway->saves);
    }

    public function test_a_newer_version_updates_an_entry_that_was_never_edited(): void
    {
        $this->importer->import($this->file());

        $report = $this->importer->import($this->file(2, 'Registrar una venta (nuevo)'));

        self::assertSame(1, $report->count(HelpImportReport::UPDATED));
        $entry = $this->gateway->findByKey('register-sale');
        self::assertSame('Registrar una venta (nuevo)', $entry?->title);
        self::assertSame(2, $entry?->seedVersion);
    }

    public function test_a_locally_edited_entry_is_kept_and_the_update_is_announced(): void
    {
        $this->importer->import($this->file());
        $edited = $this->gateway->findByKey('register-sale');
        \assert($edited !== null);
        $this->gateway->save($edited->withContent($edited, 1, 1, HelpEntry::ORIGIN_SEED));

        $report = $this->importer->import($this->file(2, 'Otro título'));

        self::assertSame(1, $report->count(HelpImportReport::KEPT));
        self::assertStringContainsString('actualización disponible (version 2 > seed_version 1)', $this->messageOf($report, 'register-sale'));
        self::assertSame('Registrar una venta', $this->gateway->findByKey('register-sale')?->title);
    }

    public function test_an_entry_created_by_hand_is_kept_and_the_conflict_is_reported(): void
    {
        $this->importer->import($this->file());
        $mine = $this->gateway->findByKey('register-sale');
        \assert($mine !== null);
        $this->gateway->save($mine->withContent($mine, 3, null, HelpEntry::ORIGIN_CUSTOM));

        $report = $this->importer->import($this->file(5, 'Del archivo'));

        self::assertStringContainsString('conflicto de clave', $this->messageOf($report, 'register-sale'));
        self::assertSame('Registrar una venta', $this->gateway->findByKey('register-sale')?->title);
    }

    public function test_overwrite_replaces_even_a_locally_edited_entry_and_resets_its_edits(): void
    {
        $this->importer->import($this->file());
        $edited = $this->gateway->findByKey('register-sale');
        \assert($edited !== null);
        $this->gateway->save($edited->withContent($edited, 4, 1, HelpEntry::ORIGIN_SEED));

        $this->importer->import($this->file(1, 'Del archivo'), false, ['register-sale']);

        $entry = $this->gateway->findByKey('register-sale');
        self::assertSame('Del archivo', $entry?->title);
        self::assertSame(0, $entry?->localVersion);
        self::assertSame(HelpEntry::ORIGIN_SEED, $entry?->origin);
    }

    public function test_dry_run_reports_but_writes_nothing(): void
    {
        $report = $this->importer->import($this->file(), true);

        self::assertTrue($report->dryRun);
        self::assertSame(2, $report->count(HelpImportReport::CREATED));
        self::assertSame([], $this->gateway->findAll());
        self::assertSame(0, $this->gateway->saves);
    }

    public function test_one_bad_entry_stops_the_whole_file_and_nothing_is_written(): void
    {
        $bad = $this->file(extra: "- key: Mal Clave\n  version: 1\n  title: x\n  steps: []");

        try {
            $this->importer->import($bad);
            self::fail('the file should have been refused');
        } catch (InvalidHelpException $e) {
            self::assertNotSame([], $e->issues);
        }

        self::assertSame([], $this->gateway->findAll());
    }

    public function test_every_problem_of_the_file_is_listed(): void
    {
        $yaml = "- key: a\n  version: 1\n  title: A\n  steps: []\n- key: b\n  version: 1\n  title: B\n  roles: [role-fantasma]\n  steps:\n    - text: x\n";

        try {
            $this->importer->import($yaml);
            self::fail('the file should have been refused');
        } catch (InvalidHelpException $e) {
            self::assertCount(2, $e->issues);
        }
    }

    public function test_a_repeated_key_in_the_file_is_refused(): void
    {
        $this->expectException(InvalidHelpException::class);
        $this->expectExceptionMessage('aparece más de una vez');

        $this->importer->import($this->file(extra: "- key: close-shift\n  version: 1\n  title: Otra\n  steps:\n    - text: x"));
    }

    public function test_next_may_point_to_an_entry_that_is_already_in_the_base(): void
    {
        $this->importer->import($this->file());

        $report = $this->importer->import("- key: later\n  version: 1\n  title: Después\n  next: close-shift\n  steps:\n    - text: x\n");

        self::assertSame(1, $report->count(HelpImportReport::CREATED));
    }

    public function test_entries_in_the_base_but_not_in_the_file_are_reported_and_kept(): void
    {
        $this->importer->import($this->file());

        $report = $this->importer->import("- key: only-one\n  version: 1\n  title: Una sola\n  steps:\n    - text: x\n");

        self::assertCount(2, $report->notInFile());
        self::assertNotNull($this->gateway->findByKey('register-sale'));
    }

    public function test_overwrite_of_a_key_that_is_not_in_the_file_is_an_error(): void
    {
        $this->expectException(InvalidHelpException::class);

        $this->importer->import($this->file(), false, ['nadie']);
    }

    public function test_broken_yaml_gives_a_clear_message_and_a_tag_that_builds_objects_is_refused(): void
    {
        try {
            $this->importer->import("- key: [sin cerrar\n");
            self::fail('broken YAML must be refused');
        } catch (InvalidHelpException $e) {
            self::assertStringContainsString('YAML', $e->getMessage());
        }

        $this->expectException(InvalidHelpException::class);
        $this->importer->import("- !php/object 'O:8:\"stdClass\":0:{}'\n");
    }

    public function test_a_file_that_is_not_a_list_is_refused(): void
    {
        $this->expectException(InvalidHelpException::class);

        $this->importer->import("key: solo\ntitle: Una\n");
    }

    private function messageOf(HelpImportReport $report, string $key): string
    {
        foreach ($report->items() as $item) {
            if ($item['key'] === $key) {
                return $item['message'];
            }
        }

        self::fail("no line for {$key}");
    }
}
