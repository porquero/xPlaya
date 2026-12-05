<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Help;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Help\HelpContextResolver;
use Xplaya\Core\Access\Help\HelpEntry;
use Xplaya\Core\Access\Help\HelpStep;

final class HelpContextResolverTest extends TestCase
{
    private HelpContextResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new HelpContextResolver();
    }

    /**
     * @param list<string>   $roles
     * @param list<string>   $entryContexts
     * @param list<HelpStep> $steps
     */
    private function entry(string $key, int $order = 0, array $roles = [], array $entryContexts = [], array $steps = [], bool $active = true): HelpEntry
    {
        return new HelpEntry('id-' . $key, $key, ucfirst($key), '', $roles, $entryContexts, $steps ?: [new HelpStep('Paso.')], $order, null, 'custom', null, 0, $active);
    }

    /** @param list<HelpEntry> $entries @return list<string> */
    private function keys(array $entries): array
    {
        return array_map(static fn (HelpEntry $e): string => $e->key, $entries);
    }

    public function test_an_exact_key_wins_over_the_wildcard(): void
    {
        $exact = $this->entry('exact', 2, steps: [new HelpStep('x', 'Venta.list')]);
        $wild = $this->entry('wild', 1, entryContexts: ['Venta.*']);

        $visible = $this->resolver->visible([$exact, $wild], [], true);

        self::assertSame(['exact'], $this->keys($this->resolver->forContext($visible, 'Venta.list')));
    }

    public function test_the_wildcard_is_used_when_nothing_matches_exactly(): void
    {
        $wild = $this->entry('wild', entryContexts: ['Venta.*']);
        $visible = $this->resolver->visible([$wild], [], true);

        self::assertSame(['wild'], $this->keys($this->resolver->forContext($visible, 'Venta.detail')));
        self::assertSame([], $this->resolver->forContext($visible, 'Producto.detail'));
    }

    public function test_the_contexts_of_the_steps_count_as_the_entrys_own(): void
    {
        $entry = $this->entry('flow', steps: [new HelpStep('a', 'Venta.list'), new HelpStep('b', 'Venta.edit')]);

        self::assertSame(['Venta.list', 'Venta.edit'], $entry->contexts());
        self::assertSame(['flow'], $this->keys($this->resolver->forContext($this->resolver->visible([$entry], [], true), 'Venta.edit')));
    }

    public function test_the_result_is_ordered_by_sort_order_then_key(): void
    {
        $entries = [
            $this->entry('c', 2, entryContexts: ['Dashboard.home']),
            $this->entry('b', 1, entryContexts: ['Dashboard.home']),
            $this->entry('a', 1, entryContexts: ['Dashboard.home']),
        ];

        $visible = $this->resolver->visible($entries, [], true);

        self::assertSame(['a', 'b', 'c'], $this->keys($this->resolver->forContext($visible, 'Dashboard.home')));
    }

    public function test_an_entry_with_roles_is_only_for_those_roles(): void
    {
        $entries = [
            $this->entry('cashiers', roles: ['role-cashier'], entryContexts: ['Dashboard.home']),
            $this->entry('everyone', entryContexts: ['Dashboard.home']),
        ];

        self::assertSame(['cashiers', 'everyone'], $this->keys($this->resolver->visible($entries, ['role-cashier'], false)));
        self::assertSame(['everyone'], $this->keys($this->resolver->visible($entries, ['role-warehouse'], false)));
        self::assertSame(['everyone'], $this->keys($this->resolver->visible($entries, [], false)));
    }

    public function test_someone_who_manages_the_help_sees_every_entry(): void
    {
        $entries = [$this->entry('cashiers', roles: ['role-cashier'])];

        self::assertSame(['cashiers'], $this->keys($this->resolver->visible($entries, [], true)));
    }

    public function test_an_inactive_entry_is_never_offered_not_even_to_whoever_manages(): void
    {
        $entries = [$this->entry('off', entryContexts: ['Dashboard.home'], active: false)];

        self::assertSame([], $this->resolver->visible($entries, [], true));
    }

    public function test_no_match_gives_an_empty_result(): void
    {
        $visible = $this->resolver->visible([$this->entry('x', entryContexts: ['Venta.list'])], [], true);

        self::assertSame([], $this->resolver->forContext($visible, 'Producto.list'));
        self::assertSame([], $this->resolver->forContext($visible, 'Dashboard.home'));
    }

    public function test_the_current_step_is_the_first_one_on_this_screen(): void
    {
        $entry = $this->entry('sale', steps: [
            new HelpStep('a', 'Venta.list'),
            new HelpStep('b', 'Venta.edit'),
            new HelpStep('c', 'Venta.edit'),
            new HelpStep('d', 'Venta.detail'),
        ]);

        self::assertSame(1, $this->resolver->currentStep($entry, 'Venta.edit'));
        self::assertSame(3, $this->resolver->currentStep($entry, 'Venta.detail'));
        self::assertNull($this->resolver->currentStep($entry, 'Producto.list'));
    }

    public function test_a_step_with_a_wildcard_is_the_current_one_on_any_view_of_that_entity(): void
    {
        $entry = $this->entry('sale', steps: [new HelpStep('a', 'Venta.list'), new HelpStep('b', 'Venta.*')]);

        self::assertSame(0, $this->resolver->currentStep($entry, 'Venta.list'));
        self::assertSame(1, $this->resolver->currentStep($entry, 'Venta.detail'));
    }
}
