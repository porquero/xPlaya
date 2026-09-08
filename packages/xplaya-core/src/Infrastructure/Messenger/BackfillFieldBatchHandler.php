<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Messenger;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\SchemaGatewayInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\SchemaJobStatus;

/**
 * Processes one batch of a field type-change backfill and, if rows remain,
 * dispatches the next one itself (docs/10 §8) - this is the
 * self-requeuing loop, not a single job holding a connection open for as
 * long as the table takes. Runs synchronously today (no transport is
 * configured, see backend/config/packages/messenger.yaml) - moving this
 * to a real async transport later is a one-line config change, not a
 * code change, because the handler already only knows about one batch.
 *
 * A batch failure is terminal for the job (docs/10 §6): this handler
 * deliberately does not rethrow, because letting the exception escape
 * would hand it to Messenger's own retry policy, and "failed requires an
 * administrator" is the whole point of that decision.
 */
#[AsMessageHandler]
final class BackfillFieldBatchHandler
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly SchemaGatewayInterface $gateway,
        private readonly MessageBusInterface $bus,
        // docs/10 bug fix: markFieldReady() de mas abajo cambia lo que
        // EntityMeta trae para esta entidad - Infrastructure solo puede
        // importar Access (deptrac.yaml), asi que esta es la interfaz, no
        // el compuesto concreto (ver el invalidate() de esa interfaz).
        private readonly EntityMetaProviderInterface $entities,
    ) {
    }

    public function __invoke(BackfillFieldBatchMessage $message): void
    {
        $job = $this->gateway->findSchemaJob($message->jobId);
        if ($job === null) {
            // Nothing to do - the job row is gone (shouldn't happen outside
            // tests re-using a database), and there is no job to fail.
            return;
        }

        // A message can be delivered more than once (at-least-once
        // delivery is Messenger's contract, not a bug) - a job already
        // past "running" just gets skipped, not reprocessed.
        if ($job->status() !== SchemaJobStatus::Pending && $job->status() !== SchemaJobStatus::Running) {
            return;
        }

        try {
            if ($job->status() === SchemaJobStatus::Pending) {
                $this->gateway->markSchemaJobRunning($job->id);
            }

            $oldField = $this->gateway->findFieldDefinitionById($job->oldFieldDefinitionId);
            $newField = $this->gateway->findFieldDefinitionById($job->newFieldDefinitionId);
            $entity = $this->gateway->findEntityDefinitionById($job->entityDefinitionId);

            if ($oldField === null || $newField === null || $entity === null) {
                throw new \RuntimeException(sprintf(
                    'Schema job "%s" references a definition that no longer exists.',
                    $job->id,
                ));
            }

            $result = $this->gateway->runBackfillBatch(
                jobId: $job->id,
                tableName: $entity['tableName'],
                oldColumnName: $oldField['columnName'],
                newColumnName: $newField['columnName'],
                newType: FieldType::from($newField['type']),
                afterId: $job->lastProcessedId,
                batchSize: self::BATCH_SIZE,
            );

            if ($result['done']) {
                $this->gateway->markFieldReady($job->newFieldDefinitionId);
                $this->entities->invalidate();
                $this->gateway->markSchemaJobApplied($job->id);

                return;
            }

            $this->bus->dispatch(new BackfillFieldBatchMessage($job->id));
        } catch (\Throwable $e) {
            $this->gateway->markSchemaJobFailed($job->id, $e->getMessage());
        }
    }
}
