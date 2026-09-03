<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Meta\SchemaJobStatus;

/**
 * The subject a Symfony\Component\Workflow\StateMachine transitions
 * (Infrastructure/SchemaJobStateMachine) - plain PHP, no Symfony import,
 * so it can be built and read from Admin/SchemaSynchronizer too. Mirrors
 * one row of xplaya_schema_job (docs/10 §8).
 *
 * getStatus()/setStatus() are named this way on purpose: they are exactly
 * what Symfony\Component\Workflow\MarkingStore\MethodMarkingStore calls
 * for a single-state marking on the "status" property.
 */
final class SchemaJob
{
    public function __construct(
        public readonly string $id,
        public readonly string $entityDefinitionId,
        public readonly string $oldFieldDefinitionId,
        public readonly string $newFieldDefinitionId,
        private SchemaJobStatus $status,
        public readonly ?string $lastProcessedId,
        public readonly ?int $rowsTotal,
        public readonly int $rowsProcessed,
        public readonly ?string $errorMessage,
    ) {
    }

    public function getStatus(): string
    {
        return $this->status->value;
    }

    public function setStatus(string $status): void
    {
        $this->status = SchemaJobStatus::from($status);
    }

    public function status(): SchemaJobStatus
    {
        return $this->status;
    }
}
