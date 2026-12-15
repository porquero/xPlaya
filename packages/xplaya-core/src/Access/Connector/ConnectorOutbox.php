<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

use Xplaya\Core\Access\Contract\ConnectorGatewayInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\OutboundCallGatewayInterface;

/**
 * Puts a call to an external system in the outgoing queue. It does no network
 * work: it checks the connector and the operation, builds the path and the
 * body from the values, and writes one row. The sending is done later by the
 * dispatcher, so a slow or broken external system can never hold up a save.
 */
final class ConnectorOutbox
{
    public function __construct(
        private readonly ConnectorGatewayInterface $connectors,
        private readonly OutboundCallGatewayInterface $calls,
        private readonly IdGeneratorInterface $ids,
        private readonly OperationRenderer $renderer = new OperationRenderer(),
    ) {
    }

    /**
     * @param array<string, mixed> $values by parameter name
     * @param list<array{field: string, isFormula: bool, value: mixed}> $onSuccess
     * @return bool false when an identical call (same key) was already queued
     * @throws \LogicException with a message fit for the rule's failure when the call cannot be queued
     */
    private bool $queuedSinceLastTake = false;

    public function enqueue(
        string $connectorName,
        string $operationCode,
        array $values,
        ?string $ruleId,
        string $entityName,
        string $recordId,
        array $onSuccess,
        string $idempotencyKey,
    ): bool {
        $connector = $this->connectors->findConnectorByName($connectorName)
            ?? throw new \LogicException(sprintf('callConnector: el conector "%s" no existe.', $connectorName));
        if (!$connector->isActive) {
            throw new \LogicException(sprintf('callConnector: el conector "%s" está desactivado.', $connectorName));
        }

        $operation = null;
        foreach ($this->connectors->findOperationsFor($connector->id) as $candidate) {
            if ($candidate->code === $operationCode) {
                $operation = $candidate;
            }
        }
        if ($operation === null) {
            throw new \LogicException(sprintf('callConnector: el conector "%s" no tiene la operación "%s".', $connectorName, $operationCode));
        }
        if ($operation->isPull()) {
            throw new \LogicException(sprintf('callConnector: "%s" es una lectura programada, no se puede pedir desde una regla.', $operationCode));
        }

        try {
            $target = $this->renderer->renderTarget($operation, $values);
        } catch (InvalidConnectorException $e) {
            throw new \LogicException(sprintf('callConnector %s.%s: %s', $connectorName, $operationCode, implode(' ', $e->problems)), 0, $e);
        }

        $queued = $this->calls->enqueue(new OutboundCall(
            $this->ids->generate(),
            $connector->id,
            $operation->code,
            $ruleId,
            $entityName,
            $recordId,
            $idempotencyKey,
            $target['path'],
            $target['body'],
            $onSuccess,
        ));
        $this->queuedSinceLastTake = $this->queuedSinceLastTake || $queued;

        return $queued;
    }

    /**
     * Whether this process queued a call since it was last asked, and forgets
     * it. The web layer asks once the response is out, to send right away
     * what the request just queued instead of waiting for the next cron pass.
     */
    public function takeQueuedFlag(): bool
    {
        $queued = $this->queuedSinceLastTake;
        $this->queuedSinceLastTake = false;

        return $queued;
    }
}
