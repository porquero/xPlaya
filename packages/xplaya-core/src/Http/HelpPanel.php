<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Symfony\Component\HttpFoundation\Request;
use Xplaya\Core\Access\Contract\HelpGatewayInterface;
use Xplaya\Core\Access\Help\AdminHelpContexts;
use Xplaya\Core\Access\Help\HelpContextKey;
use Xplaya\Core\Access\Help\HelpContextResolver;
use Xplaya\Core\Access\Help\HelpEntry;
use Xplaya\Core\Access\Help\HelpText;

/**
 * What the help panel of a page needs, worked out on the server when the page
 * is rendered: which entries this screen offers, the whole list of what the
 * person may read (so the panel can open any of them without asking again),
 * and where the person is inside each. Null when the screen has no help, and
 * then the button is not drawn.
 *
 * The screen's name comes from the route: the generic record screens carry
 * the entity in `{type}`, and a screen of its own declares it with a
 * `_help_context` default on its route. Creating a record and editing it are
 * the same screen for help.
 */
final class HelpPanel
{
    private const ENTITY_ROUTES = [
        'xplaya_entity_list' => 'list',
        'xplaya_entity_new' => 'edit',
        'xplaya_entity_edit' => 'edit',
        'xplaya_entity_detail' => 'detail',
    ];

    public function __construct(
        private readonly HelpGatewayInterface $help,
        private readonly HelpContextResolver $resolver,
        private readonly HelpAccess $access,
    ) {
    }

    public function contextOf(Request $request): ?string
    {
        $declared = $request->attributes->get('_help_context');
        if (is_string($declared) && $declared !== '') {
            return $declared;
        }

        $screen = AdminHelpContexts::forRoute((string) $request->attributes->get('_route'));
        if ($screen !== null) {
            return $screen;
        }

        $view = self::ENTITY_ROUTES[(string) $request->attributes->get('_route')] ?? null;
        $type = $request->attributes->get('type');

        return $view !== null && is_string($type) && $type !== '' ? HelpContextKey::forEntity($type, $view) : null;
    }

    /**
     * @return array{context: string, matching: list<string>, all: list<string>, entries: array<string, array<string, mixed>>}|null
     */
    public function forRequest(Request $request): ?array
    {
        $context = $this->contextOf($request);
        $actor = $this->access->actor();
        if ($context === null || $actor === null) {
            return null;
        }

        try {
            $seesAll = $this->access->canManage();
            $candidates = $this->help->findActiveByContexts(array_values(array_filter([$context, HelpContextKey::wildcardOf($context)])));
            $matching = $this->resolver->forContext($this->resolver->visible($candidates, $actor->roleIds, $seesAll), $context);
            if ($matching === []) {
                return null;
            }

            $visible = $this->resolver->visible($this->help->findAll(), $actor->roleIds, $seesAll);
        } catch (\PDOException) {
            // Before the help tables exist (a base not yet migrated) a page must still open.
            return null;
        }

        $titles = [];
        foreach ($visible as $entry) {
            $titles[$entry->key] = $entry->title;
        }
        $entries = [];
        foreach ($visible as $entry) {
            $entries[$entry->key] = $this->describe($entry, $context, $titles);
        }

        return [
            'context' => $context,
            'matching' => array_map(static fn (HelpEntry $e): string => $e->key, $matching),
            'all' => array_map(static fn (HelpEntry $e): string => $e->key, $visible),
            'entries' => $entries,
        ];
    }

    /**
     * @param array<string, string> $titles Title by key of everything the person can see: "next" only shows when it points to one of them.
     * @return array<string, mixed>
     */
    private function describe(HelpEntry $entry, string $context, array $titles): array
    {
        return [
            'key' => $entry->key,
            'title' => $entry->title,
            'summary' => $entry->summary,
            'steps' => array_map(static fn ($step): array => ['html' => HelpText::toHtml($step->text), 'context' => $step->context], $entry->steps),
            'current' => $this->resolver->currentStep($entry, $context),
            'next' => $entry->nextKey !== null && isset($titles[$entry->nextKey]) ? ['key' => $entry->nextKey, 'title' => $titles[$entry->nextKey]] : null,
        ];
    }
}
