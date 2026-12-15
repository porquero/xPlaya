<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

use Xplaya\Core\Access\ActivityLog;
use Xplaya\Core\Access\Contract\ConnectorGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\ExpressionEvaluatorInterface;
use Xplaya\Core\Access\Contract\HttpCallerInterface;
use Xplaya\Core\Access\Contract\OutboundCallGatewayInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;

/**
 * Sends what the outgoing queue holds: claims the calls that are due, makes
 * each one, and records how it went.
 *
 *  - a success code finishes the call and writes the rule's "onSuccess" values
 *    on the record that originated it, as the system actor and through
 *    DataAccess, so permissions, formulas and rules apply as to any change;
 *  - a timeout, a network error, 408, 429 or 5xx is temporary: the call goes
 *    back to the queue with a growing delay (and the external system's
 *    Retry-After when it gives one);
 *  - any other answer (a 4xx: the request is wrong or the login was refused)
 *    is permanent, because repeating it would not change it;
 *  - when the attempts run out the call is dead and the record's history gets
 *    a note, so the people who work on the record can see it.
 *
 * No Symfony imports.
 */
final class OutboundDispatcher
{
    /** Seconds to wait after the 1st, 2nd... failed attempt: 1 min, 5 min, 15 min, 1 h, 6 h, 24 h. */
    public const RETRY_DELAYS = [60, 300, 900, 3600, 21600, 86400];

    public const BATCH = 20;

    public const CLAIM_SECONDS = 90;

    public function __construct(
        private readonly OutboundCallGatewayInterface $calls,
        private readonly ConnectorGatewayInterface $connectors,
        private readonly HttpCallerInterface $caller,
        private readonly SecretCipherInterface $cipher,
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly ExpressionEvaluatorInterface $expressions,
        private readonly SystemActorProviderInterface $systemActor,
        private readonly ?ActivityLog $activityLog = null,
        private readonly OperationRenderer $renderer = new OperationRenderer(),
    ) {
    }

    /**
     * Keeps claiming and sending until nothing is due or the time budget is
     * spent. A pass can free the next call for the same record, so one run
     * sends a whole sequence of states in order.
     *
     * @return array{sent: int, retried: int, dead: int}
     */
    public function dispatchDue(int $budgetSeconds = 50): array
    {
        $deadline = microtime(true) + $budgetSeconds;
        $report = ['sent' => 0, 'retried' => 0, 'dead' => 0];

        do {
            $batch = $this->calls->claimDue(self::BATCH, self::CLAIM_SECONDS);
            foreach ($batch as $call) {
                if (microtime(true) >= $deadline) {
                    // Not sent: give it back right away instead of leaving it claimed.
                    $this->calls->markFailed($call->id, null, 'Se agotó el tiempo de la pasada; se reintentará enseguida.', 0);
                    continue;
                }
                $outcome = $this->send($call);
                $report[$outcome]++;
            }
        } while ($batch !== [] && microtime(true) < $deadline);

        return $report;
    }

    /** @return 'sent'|'retried'|'dead' */
    private function send(OutboundCall $call): string
    {
        $connector = $this->connectors->findConnector($call->connectorId);
        $operation = null;
        foreach ($connector !== null ? $this->connectors->findOperationsFor($connector->id) : [] as $candidate) {
            if ($candidate->code === $call->operationCode) {
                $operation = $candidate;
            }
        }
        if ($connector === null || $operation === null) {
            return $this->die($call, null, 'El conector o la operación ya no existen.');
        }
        if (!$connector->isActive) {
            // Paused on purpose: wait, without burning an attempt.
            $this->calls->markFailed($call->id, null, 'El conector está desactivado.', 300);

            return 'retried';
        }

        try {
            $request = $this->renderer->assemble($connector, $operation->method, $call->requestPath, $call->requestBody, $this->secretFor($connector), $call->idempotencyKey);
        } catch (InvalidConnectorException $e) {
            return $this->die($call, null, implode(' ', $e->problems));
        }

        $response = $this->caller->send($request);

        if ($response->gotAnswer() && $operation->isSuccess($response->statusCode)) {
            $this->calls->markDone($call->id, $response->statusCode, $response->bodyExcerpt);
            $this->applyOnSuccess($call);

            return 'sent';
        }

        if ($response->gotAnswer() && !$this->isTemporary($response->statusCode)) {
            return $this->die($call, $response->statusCode, sprintf('El sistema rechazó la llamada con el código %d.', $response->statusCode));
        }

        $reason = $response->gotAnswer() ? sprintf('El sistema respondió %d.', $response->statusCode) : (string) $response->error;
        if ($call->attempts >= $connector->maxAttempts) {
            return $this->die($call, $response->gotAnswer() ? $response->statusCode : null, sprintf('%s Se agotaron los %d intentos.', $reason, $connector->maxAttempts), $connector);
        }

        $delay = self::RETRY_DELAYS[min($call->attempts, count(self::RETRY_DELAYS)) - 1] ?? end(self::RETRY_DELAYS);
        $this->calls->markFailed($call->id, $response->gotAnswer() ? $response->statusCode : null, $reason, max($delay, $response->retryAfterSeconds ?? 0));

        return 'retried';
    }

    private function isTemporary(int $status): bool
    {
        return $status === 408 || $status === 429 || $status >= 500;
    }

    private function secretFor(Connector $connector): ?string
    {
        if (!$connector->authType->needsSecret()) {
            return null;
        }
        $stored = $this->connectors->findEncryptedSecret($connector->id);

        return $stored === null ? null : $this->cipher->decrypt($stored);
    }

    /** @return 'dead' */
    private function die(OutboundCall $call, ?int $status, string $reason, ?Connector $connector = null): string
    {
        $this->calls->markDead($call->id, $status, $reason);

        $label = $connector?->label ?? $call->connectorId;
        $this->note($call, sprintf('No se pudo avisar a "%s" (%s): %s', $label, $call->operationCode, $reason));

        return 'dead';
    }

    private function note(OutboundCall $call, string $text): void
    {
        if ($this->activityLog === null || !$this->entities->has($call->entityName)) {
            return;
        }

        try {
            $this->activityLog->recordAutomationComment($this->entities->get($call->entityName), $call->recordId, $this->systemActor->actor(), $text);
        } catch (\Throwable) {
            // The history is a courtesy; failing to write it must not undo the outcome already recorded.
        }
    }

    private function applyOnSuccess(OutboundCall $call): void
    {
        if ($call->onSuccess === [] || !$this->entities->has($call->entityName)) {
            return;
        }

        $actor = $this->systemActor->actor();
        try {
            $record = $this->dataAccess->find($call->entityName, $call->recordId, $actor);
            if ($record === null) {
                return;
            }
            $record += ['id' => $call->recordId];
            $meta = $this->entities->get($call->entityName);

            $changes = [];
            foreach ($call->onSuccess as $assignment) {
                $changes[$assignment['field']] = $assignment['isFormula']
                    ? $this->expressions->evaluateExpression((string) $assignment['value'], $meta, $record, ['previous' => $record, 'target' => $record, 'created' => []])
                    : $assignment['value'];
            }
            $this->dataAccess->update($call->entityName, $call->recordId, $changes, $actor);
        } catch (\Throwable $e) {
            // The other system already has the change: do not retry the call, just say what went wrong here.
            $this->calls->appendNote($call->id, 'No se pudo actualizar el registro tras el envío: ' . $e->getMessage());
        }
    }
}
