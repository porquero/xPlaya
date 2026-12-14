<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\ActivityEntry;
use Xplaya\Core\Access\ActivityLog;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\SystemRecords;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\RecordLabel;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /admin/activity - el historial de TODOS los registros, de lo más nuevo
 * a lo más antiguo, filtrable por entidad, persona y tipo de movimiento.
 *
 * Solo administradores, y aun así cada entrada se muestra únicamente si quien
 * mira puede leer su registro (DataAccess::find con su propio contexto): de
 * un cambio solo se ven los campos que esa persona puede leer, y el nombre y
 * el enlace del registro salen de lo que puede ver. Las entradas de un
 * registro ya borrado no se pueden comprobar, así que solo las ve un
 * administrador de plataforma.
 */
#[AsController]
final class ActivityAdminPageController
{
    private const PAGE_SIZE = 50;
    private const KINDS = [
        ActivityEntry::CREATED,
        ActivityEntry::UPDATED,
        ActivityEntry::DELETED,
        ActivityEntry::COMMENT,
        ActivityEntry::AUTOMATION_COMMENT,
    ];

    public function __construct(
        private readonly ActivityLog $activityLog,
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly SystemSettingsAdministrator $systemSettings,
        private readonly AutomationRuleGatewayInterface $rules,
        private readonly Labels $labels,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/activity', name: 'xplaya_admin_activity', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $entity = $this->entityFilter((string) $request->query->get('entity', ''));
        $person = trim((string) $request->query->get('actor', ''));
        $person = $person === '' ? null : $person;
        $kind = (string) $request->query->get('kind', '');
        $kind = in_array($kind, self::KINDS, true) ? $kind : null;
        $page = max(1, (int) $request->query->get('page', 1));

        // Se pide uno más que la página para saber si hay otra.
        $found = $this->activityLog->search($entity, $person, $kind, self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE);
        $hasMore = count($found) > self::PAGE_SIZE;

        $entries = $this->entries(array_slice($found, 0, self::PAGE_SIZE), $actor);

        return new Response($this->twig->render('@XplayaCore/admin/activity/list.html.twig', [
            'entries' => $entries,
            'entity' => $entity,
            'person' => $person,
            'kind' => $kind,
            'page' => $page,
            'hasMore' => $hasMore,
            'entityOptions' => $this->entityOptions(),
            'personOptions' => $this->personOptions($actor),
            'kinds' => self::KINDS,
        ]));
    }

    private function entityFilter(string $name): ?string
    {
        return $name !== '' && $this->entities->has($name) ? $name : null;
    }

    /** @return array<int, array{value: string, label: string}> */
    private function entityOptions(): array
    {
        $options = [];
        foreach ($this->entities->all() as $meta) {
            if ($meta->recordsHistory) {
                $options[] = ['value' => $meta->name, 'label' => $this->labels->entity($meta->name)];
            }
        }
        usort($options, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $options;
    }

    /** @return array<int, array{value: string, label: string}> */
    private function personOptions(UserContext $actor): array
    {
        $options = [];
        foreach ($this->activityLog->actorIds() as $id) {
            $options[] = ['value' => $id, 'label' => $this->actorLabel($id, $actor)];
        }
        usort($options, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $options;
    }

    /**
     * @param array<int, ActivityEntry> $found
     *
     * @return array<int, array<string, mixed>>
     */
    private function entries(array $found, UserContext $actor): array
    {
        $dateFormat = $this->systemSettings->getDateFormat();
        $timeFormat = $this->systemSettings->getTimeFormat();

        /** @var array<string, ?array<string, mixed>> $rows La fila legible de cada registro, una sola consulta por registro */
        $rows = [];
        $gone = [];
        $actors = [];
        $ruleNames = [];
        $result = [];

        foreach ($found as $entry) {
            if (!$this->entities->has($entry->parentType)) {
                continue;
            }
            $meta = $this->entities->get($entry->parentType);

            $key = $entry->parentType . '#' . $entry->parentId;
            if (!array_key_exists($key, $rows)) {
                try {
                    $rows[$key] = $this->dataAccess->find($entry->parentType, $entry->parentId, $actor);
                } catch (AccessException) {
                    $rows[$key] = null;
                }
            }
            $row = $rows[$key];

            // Sin fila legible: si el historial del propio registro muestra que
            // se eliminó, se dice así; si no, solo que no está disponible.
            if ($row === null && !array_key_exists($key, $gone)) {
                $gone[$key] = array_filter(
                    $this->activityLog->entriesFor($entry->parentType, $entry->parentId, 100),
                    static fn (ActivityEntry $e): bool => $e->kind === ActivityEntry::DELETED,
                ) !== [];
            }

            // Sin acceso (o borrado): solo un administrador de plataforma lo ve.
            if ($row === null && !$actor->isPlatformAdmin) {
                continue;
            }

            $fields = [];
            if ($entry->kind === ActivityEntry::UPDATED) {
                $fields = $row === null
                    ? $entry->changedFields
                    : array_values(array_filter($entry->changedFields, static fn (string $name): bool => array_key_exists($name, $row)));
                if ($fields === []) {
                    continue;
                }
            }

            $actors[$entry->actorUserId] ??= $this->actorLabel($entry->actorUserId, $actor);
            $ruleNames[$entry->ruleId ?? ''] ??= $entry->ruleId === null ? null : ($this->rules->find($entry->ruleId)['name'] ?? null);

            $raw = substr($entry->createdAt, 0, 19);
            $parts = explode(' ', $raw, 2);
            $when = $dateFormat->render($parts[0]) ?? $parts[0];
            if (isset($parts[1])) {
                $when .= ' ' . ($timeFormat->render($parts[1]) ?? $parts[1]);
            }

            $result[] = [
                'kind' => $entry->kind,
                'when' => $when,
                'actor' => $actors[$entry->actorUserId],
                'ruleName' => $ruleNames[$entry->ruleId ?? ''],
                'entityType' => $entry->parentType,
                'entityLabel' => $this->labels->entity($entry->parentType),
                'recordId' => $entry->parentId,
                'recordLabel' => $row === null ? $entry->parentId : RecordLabel::of($meta, $row, $entry->parentId),
                'canOpen' => $row !== null,
                'recordState' => $row !== null ? 'available' : (($gone[$key] ?? false) ? 'deleted' : 'unavailable'),
                'fields' => array_map(fn (string $name): string => $this->labels->field($entry->parentType, $name), $fields),
                'body' => $entry->body,
            ];
        }

        return $result;
    }

    private function actorLabel(string $userId, UserContext $actor): string
    {
        if ($userId === SystemRecords::USER_ID) {
            return 'Sistema';
        }

        try {
            $user = $this->dataAccess->find('User', $userId, $actor);
        } catch (AccessException) {
            $user = null;
        }

        return (string) ($user['name'] ?? $userId);
    }
}
