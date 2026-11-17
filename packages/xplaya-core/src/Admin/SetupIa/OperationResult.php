<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * Lo que pasó al ejecutar una operación del plan. Una operación sin
 * resultado está "pendiente"; con resultado queda "hecha" o "fallida".
 */
final class OperationResult
{
    public const DONE = 'hecha';
    public const FAILED = 'fallida';
    public const PENDING = 'pendiente';

    public function __construct(
        public readonly string $operationId,
        public readonly string $status,
        public readonly string $message,
    ) {
    }

    public static function done(string $operationId, string $message): self
    {
        return new self($operationId, self::DONE, $message);
    }

    public static function failed(string $operationId, string $message): self
    {
        return new self($operationId, self::FAILED, $message);
    }

    public function isDone(): bool
    {
        return $this->status === self::DONE;
    }

    /** @return array{operationId: string, status: string, message: string} */
    public function toArray(): array
    {
        return ['operationId' => $this->operationId, 'status' => $this->status, 'message' => $this->message];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self((string) ($data['operationId'] ?? ''), (string) ($data['status'] ?? self::FAILED), (string) ($data['message'] ?? ''));
    }
}
