<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

use Xplaya\Core\Access\Contract\ConnectorGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\HttpCallerInterface;
use Xplaya\Core\Access\Contract\PullGatewayInterface;
use Xplaya\Core\Access\Contract\ScheduleCalculatorInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Contract\TimeZoneProviderInterface;
use Xplaya\Core\Access\Query\QueryCriteria;

/**
 * Runs the scheduled reads that are due: asks the other system, and creates
 * or updates a local record for each item it returns. Everything is saved as
 * the system actor through DataAccess, so formulas and rules fire as they do
 * for a manual save, and an item that cannot be saved is counted and skipped
 * without stopping the rest. A read that fails changes nothing and is tried
 * again at the next moment on the timetable.
 *
 * No Symfony imports.
 */
final class PullRunner
{
    /** Items looked at per run; more than this waits for the next run, and the report says so. */
    public const MAX_ITEMS = 5000;

    public function __construct(
        private readonly PullGatewayInterface $pulls,
        private readonly ConnectorGatewayInterface $connectors,
        private readonly HttpCallerInterface $caller,
        private readonly SecretCipherInterface $cipher,
        private readonly DataAccessInterface $dataAccess,
        private readonly SystemActorProviderInterface $systemActor,
        private readonly ScheduleCalculatorInterface $schedules,
        private readonly TimeZoneProviderInterface $zone,
        private readonly OperationRenderer $renderer = new OperationRenderer(),
    ) {
    }

    /** @return list<PullReport> */
    public function runDue(\DateTimeImmutable $now): array
    {
        $operations = $this->pullOperations();
        foreach ($operations as [, $operation]) {
            $this->pulls->ensureState($operation->id);
        }

        $reports = [];
        foreach ($this->pulls->findDue() as $due) {
            if (!isset($operations[$due['operationId']])) {
                continue;
            }
            [$connector, $operation] = $operations[$due['operationId']];
            if (!$connector->isActive || $operation->pull === null) {
                continue;
            }

            $next = $this->schedules->nextRunAfter($operation->pull->schedule, $now, $this->zone->timeZone())
                ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            if ($this->pulls->claim($operation->id, $due['nextRunAt'], $next)) {
                $reports[] = $this->process($connector, $operation, $operation->pull, $due['cursor'], 'schedule', $now);
            }
        }

        return $reports;
    }

    /**
     * One operation right now, whatever its timetable says (the "run now"
     * button). The timetable itself does not move.
     *
     * @throws \LogicException when it is not a scheduled read, its connector is off, or it is already being read
     */
    public function runNow(string $operationId, \DateTimeImmutable $now): PullReport
    {
        $operations = $this->pullOperations();
        if (!isset($operations[$operationId]) || $operations[$operationId][1]->pull === null) {
            throw new \LogicException('La operación no existe o no es una lectura programada.');
        }
        [$connector, $operation] = $operations[$operationId];
        if (!$connector->isActive) {
            throw new \LogicException('El conector está desactivado.');
        }

        $this->pulls->ensureState($operationId);
        $state = $this->pulls->findOne($operationId);
        if ($state === null || !$this->pulls->claim($operationId, $state['nextRunAt'], $state['nextRunAt'])) {
            throw new \LogicException('Esta lectura ya se está ejecutando.');
        }

        return $this->process($connector, $operation, $operation->pull, $state['cursor'], 'manual', $now);
    }

    /** @return array<string, array{0: Connector, 1: ConnectorOperation}> */
    private function pullOperations(): array
    {
        $found = [];
        foreach ($this->connectors->findAllConnectors() as $connector) {
            foreach ($this->connectors->findOperationsFor($connector->id) as $operation) {
                if ($operation->isPull()) {
                    $found[$operation->id] = [$connector, $operation];
                }
            }
        }

        return $found;
    }

    private function process(Connector $connector, ConnectorOperation $operation, PullConfig $config, ?string $cursor, string $trigger, \DateTimeImmutable $now): PullReport
    {
        $started = microtime(true);
        $report = new PullReport($operation->id, $trigger);

        try {
            $this->read($connector, $operation, $config, $cursor, $report);
        } catch (\Throwable $e) {
            // Whatever goes wrong must still release the operation and be written down.
            $report->error ??= mb_substr($e->getMessage(), 0, 300);
        }

        $report->durationMs = (int) round((microtime(true) - $started) * 1000);
        $this->pulls->recordRun($report);

        // The cursor moves only after a read that finished: otherwise the next run asks for the same items again.
        $moveCursor = $config->sinceParam !== null && $report->error === null && !$report->truncated;
        $this->pulls->finish($operation->id, $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), $moveCursor);

        return $report;
    }

    private function read(Connector $connector, ConnectorOperation $operation, PullConfig $config, ?string $cursor, PullReport $report): void
    {
        $secret = $connector->authType->needsSecret() ? $this->cipherSecret($connector) : null;
        $actor = $this->systemActor->actor();
        $previousFirst = null;

        for ($page = 1; $page <= $config->maxPages; ++$page) {
            $extra = [];
            if ($config->sinceParam !== null && $cursor !== null) {
                $extra[$config->sinceParam] = $cursor;
            }
            if ($config->pageParam !== null) {
                $extra[$config->pageParam] = $page;
            }

            try {
                $path = $this->renderer->renderTarget($operation, [])['path'];
                if ($extra !== []) {
                    $path .= (str_contains($path, '?') ? '&' : '?') . http_build_query($extra, '', '&', PHP_QUERY_RFC3986);
                }
                $request = $this->renderer->assemble($connector, 'GET', $path, null, $secret, null);
            } catch (InvalidConnectorException $e) {
                $report->error = implode(' ', $e->problems);

                return;
            }

            $response = $this->caller->send($request);
            if (!$response->gotAnswer()) {
                $report->error = (string) $response->error;

                return;
            }
            if (!$operation->isSuccess($response->statusCode)) {
                $report->error = sprintf('El sistema respondió %d.', $response->statusCode);

                return;
            }

            $decoded = json_decode((string) $response->body, true);
            if (!is_array($decoded)) {
                $report->error = 'La respuesta no es un JSON que se pueda leer.';

                return;
            }
            $items = $config->itemsPath === '' ? $decoded : self::dig($decoded, $config->itemsPath)[1] ?? null;
            if (!is_array($items) || ($items !== [] && !array_is_list($items))) {
                $report->error = sprintf('No se encontró una lista en "%s".', $config->itemsPath === '' ? 'la respuesta' : $config->itemsPath);

                return;
            }
            if ($items === []) {
                return;
            }

            // An API that ignores the page parameter would give the same page forever.
            $first = self::dig($items[0], $config->externalIdPath)[1] ?? null;
            if ($page > 1 && $first !== null && $first === $previousFirst) {
                return;
            }
            $previousFirst = $first;

            foreach ($items as $item) {
                if ($report->read >= self::MAX_ITEMS) {
                    $report->truncated = true;

                    return;
                }
                ++$report->read;
                $this->save($config, $item, $actor, $report);
            }

            if ($config->pageParam === null) {
                return;
            }
        }

        // The last allowed page still had items: there may be more.
        $report->truncated = true;
    }

    private function save(PullConfig $config, mixed $item, \Xplaya\Core\Access\UserContext $actor, PullReport $report): void
    {
        if (!is_array($item)) {
            ++$report->errors;
            $report->problem('Un elemento de la lista no es un objeto.');

            return;
        }

        $externalId = self::dig($item, $config->externalIdPath)[1] ?? null;
        if (!is_scalar($externalId) || is_bool($externalId) || (string) $externalId === '') {
            ++$report->errors;
            $report->problem(sprintf('Un elemento no trae el identificador en "%s".', $config->externalIdPath));

            return;
        }
        $externalId = (string) $externalId;

        $changes = [];
        foreach ($config->mapping as $line) {
            [$found, $value] = self::dig($item, $line['path']);
            if (!$found || $value === null) {
                continue;
            }
            if (!is_scalar($value)) {
                ++$report->warnings;
                $report->problem(sprintf('El valor de "%s" (elemento %s) no es un dato simple y no se guardó.', $line['path'], $externalId));
                continue;
            }
            if ($line['valueMap'] !== []) {
                $key = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                if (!array_key_exists($key, $line['valueMap'])) {
                    ++$report->warnings;
                    $report->problem(sprintf('El valor "%s" de "%s" (elemento %s) no tiene traducción y no se guardó.', $key, $line['path'], $externalId));
                    continue;
                }
                $value = $line['valueMap'][$key];
            }
            $changes[$line['field']] = $value;
        }

        try {
            $existing = $this->dataAccess->list($config->entity, new QueryCriteria(filters: [$config->externalIdField => $externalId], limit: 1), $actor)->rows[0] ?? null;

            if ($existing === null) {
                $this->dataAccess->create($config->entity, $changes + [$config->externalIdField => $externalId], $actor);
                ++$report->created;

                return;
            }

            $different = array_filter($changes, static fn (mixed $value, string $field): bool => self::text($existing[$field] ?? null) !== self::text($value), ARRAY_FILTER_USE_BOTH);
            if ($different === []) {
                ++$report->unchanged;

                return;
            }
            $this->dataAccess->update($config->entity, (string) $existing['id'], $different, $actor);
            ++$report->updated;
        } catch (\Throwable $e) {
            ++$report->errors;
            $report->problem(sprintf('Elemento %s: %s', $externalId, $e->getMessage()));
        }
    }

    private function cipherSecret(Connector $connector): ?string
    {
        $stored = $this->connectors->findEncryptedSecret($connector->id);

        return $stored === null ? null : $this->cipher->decrypt($stored);
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * @return array{0: bool, 1: mixed} whether the path exists, and what is there
     */
    private static function dig(mixed $data, string $path): array
    {
        foreach (explode('.', $path) as $segment) {
            if (!is_array($data) || !array_key_exists($segment, $data)) {
                return [false, null];
            }
            $data = $data[$segment];
        }

        return [true, $data];
    }
}
