<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\FieldSequenceGatewayInterface;
use Xplaya\Core\Access\Meta\Autonumber;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * The autonumber counters in plain PDO, over the same connection as every
 * other write (see PdoFactory), so a number taken inside a save's transaction
 * is undone with it. The number is taken with one UPDATE that reads and
 * increments in the same statement and hands the old value back through
 * LAST_INSERT_ID(), which is per connection: concurrent saves queue on the row
 * lock and each gets its own number.
 */
final class PdoFieldSequenceGateway implements FieldSequenceGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function create(string $entityName, string $fieldName, string $prefix, int $padLength, int $nextNumber): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT IGNORE INTO {$this->naming->physical('field_sequence')}
                (entity_name, field_name, prefix, pad_length, next_number)
             VALUES (:entity, :field, :prefix, :pad, :next)"
        );
        $stmt->execute(['entity' => $entityName, 'field' => $fieldName, 'prefix' => $prefix, 'pad' => $padLength, 'next' => $nextNumber]);
    }

    public function next(string $entityName, string $fieldName): string
    {
        $table = $this->naming->physical('field_sequence');
        $update = $this->pdo->prepare(
            "UPDATE {$table}
             SET next_number = LAST_INSERT_ID(next_number) + 1
             WHERE entity_name = :entity AND field_name = :field"
        );
        $update->execute(['entity' => $entityName, 'field' => $fieldName]);
        if ($update->rowCount() === 0) {
            throw new \LogicException(sprintf('El campo "%s" de "%s" no tiene un contador de numeración.', $fieldName, $entityName));
        }

        $number = (int) $this->pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();

        $read = $this->pdo->prepare("SELECT prefix, pad_length FROM {$table} WHERE entity_name = :entity AND field_name = :field");
        $read->execute(['entity' => $entityName, 'field' => $fieldName]);
        $row = $read->fetch(PDO::FETCH_ASSOC);

        return Autonumber::format((string) $row['prefix'], (int) $row['pad_length'], $number);
    }

    public function find(string $entityName, string $fieldName): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT prefix, pad_length, next_number
             FROM {$this->naming->physical('field_sequence')}
             WHERE entity_name = :entity AND field_name = :field"
        );
        $stmt->execute(['entity' => $entityName, 'field' => $fieldName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'prefix' => (string) $row['prefix'],
            'padLength' => (int) $row['pad_length'],
            'nextNumber' => (int) $row['next_number'],
        ];
    }

    public function update(string $entityName, string $fieldName, string $prefix, int $padLength, int $nextNumber): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_sequence')}
             SET prefix = :prefix, pad_length = :pad, next_number = :next
             WHERE entity_name = :entity AND field_name = :field"
        );
        $stmt->execute(['entity' => $entityName, 'field' => $fieldName, 'prefix' => $prefix, 'pad' => $padLength, 'next' => $nextNumber]);
    }
}
