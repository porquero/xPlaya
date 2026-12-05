<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Help;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Help\HelpEntryValidator;
use Xplaya\Core\Access\Meta\EntityMeta;

final class HelpEntryValidatorTest extends TestCase
{
    private HelpEntryValidator $validator;

    protected function setUp(): void
    {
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

        $this->validator = new HelpEntryValidator($entities, new InMemoryHelpGateway());
    }

    /** @return array<string, mixed> */
    private function entry(array $override = []): array
    {
        return $override + [
            'key' => 'register-sale',
            'version' => 1,
            'title' => 'Registrar una venta',
            'summary' => 'Cobra los productos.',
            'roles' => ['role-cashier'],
            'contexts' => ['Dashboard.home'],
            'sort_order' => 6,
            'next' => 'close-shift',
            'steps' => [
                ['text' => 'Entra a **Ventas**.', 'context' => 'Venta.list'],
                ['text' => 'Guarda.', 'context' => 'Venta.edit'],
            ],
        ];
    }

    /** @return list<string> */
    private function issues(mixed $raw, bool $requireVersion = false): array
    {
        return $this->validator->validate($raw, ['close-shift'], $requireVersion)->issues;
    }

    public function test_a_sound_entry_is_accepted_with_its_contexts_derived(): void
    {
        $result = $this->validator->validate($this->entry(), ['close-shift'], true);

        self::assertTrue($result->isValid());
        self::assertSame(1, $result->version);
        self::assertSame(['Dashboard.home', 'Venta.list', 'Venta.edit'], $result->content?->contexts());
    }

    public function test_the_key_must_be_a_slug(): void
    {
        foreach (['Register_Sale', 'a b', '-x', 'x-', 'a--b', ''] as $key) {
            self::assertNotSame([], $this->issues($this->entry(['key' => $key])), "'{$key}' must be refused");
        }
        self::assertSame([], $this->issues($this->entry(['key' => 'a1-b2'])));
    }

    public function test_title_and_steps_are_required(): void
    {
        $issues = $this->issues($this->entry(['title' => '', 'steps' => []]));

        self::assertTrue($this->mentions($issues, 'falta "title"'));
        self::assertTrue($this->mentions($issues, 'faltan los pasos'));
    }

    public function test_a_context_must_name_a_real_entity_a_valid_view_or_a_special_context(): void
    {
        self::assertSame([], $this->issues($this->entry(['contexts' => ['Venta.*', 'Producto.detail', 'Dashboard.home']])));

        self::assertTrue($this->mentions($this->issues($this->entry(['contexts' => ['Fantasma.list']])), 'entidad que no existe'));
        self::assertTrue($this->mentions($this->issues($this->entry(['contexts' => ['Venta.grid']])), 'no tiene la forma'));
        self::assertTrue($this->mentions($this->issues($this->entry(['contexts' => ['Otro.home']])), 'no tiene la forma'));
    }

    public function test_the_context_of_a_step_is_checked_and_the_message_names_the_step(): void
    {
        $issues = $this->issues($this->entry(['steps' => [['text' => 'x', 'context' => 'Fantasma.edit']]]));

        self::assertTrue($this->mentions($issues, '(paso 1)'));
    }

    public function test_the_roles_must_exist(): void
    {
        $issues = $this->issues($this->entry(['roles' => ['role-cashier', 'role-fantasma']]));

        self::assertCount(1, $issues);
        self::assertTrue($this->mentions($issues, 'role-fantasma'));
    }

    public function test_next_must_point_to_a_known_key_other_than_itself(): void
    {
        self::assertTrue($this->mentions($this->issues($this->entry(['next' => 'nadie'])), 'no existe'));
        self::assertTrue($this->mentions($this->issues($this->entry(['next' => 'register-sale'])), 'misma ayuda'));
        self::assertSame([], $this->issues($this->entry(['next' => null])));
    }

    public function test_a_seed_file_must_say_the_version(): void
    {
        $withoutVersion = $this->entry();
        unset($withoutVersion['version']);

        self::assertSame([], $this->issues($withoutVersion));
        self::assertTrue($this->mentions($this->issues($withoutVersion, true), 'falta "version"'));
        self::assertTrue($this->mentions($this->issues($this->entry(['version' => 0]), true), '"version" debe ser'));
    }

    public function test_sizes_are_limited(): void
    {
        self::assertNotSame([], $this->issues($this->entry(['title' => str_repeat('a', 151)])));
        self::assertNotSame([], $this->issues($this->entry(['summary' => str_repeat('a', 301)])));
        self::assertNotSame([], $this->issues($this->entry(['steps' => array_fill(0, 31, ['text' => 'x'])])));
        self::assertNotSame([], $this->issues($this->entry(['steps' => [['text' => str_repeat('a', 501)]]])));
        self::assertNotSame([], $this->issues($this->entry(['title' => "dos\nlíneas"])));
    }

    public function test_an_unknown_field_is_reported_so_a_typo_does_not_pass_silently(): void
    {
        self::assertTrue($this->mentions($this->issues($this->entry(['step' => []])), 'el campo "step" no existe'));
        self::assertTrue($this->mentions($this->issues($this->entry(['steps' => [['text' => 'x', 'contexto' => 'Venta.list']]])), 'campo que no existe'));
    }

    public function test_every_problem_is_reported_not_only_the_first(): void
    {
        $issues = $this->issues($this->entry(['key' => 'Mal Clave', 'title' => '', 'roles' => ['x'], 'contexts' => ['Nada.list']]));

        self::assertGreaterThanOrEqual(4, count($issues));
    }

    public function test_something_that_is_not_a_map_is_refused(): void
    {
        self::assertNotSame([], $this->issues('texto'));
        self::assertNotSame([], $this->issues([['key' => 'x']]));
    }

    /** @param list<string> $issues */
    private function mentions(array $issues, string $text): bool
    {
        foreach ($issues as $issue) {
            if (str_contains($issue, $text)) {
                return true;
            }
        }

        return false;
    }
}
