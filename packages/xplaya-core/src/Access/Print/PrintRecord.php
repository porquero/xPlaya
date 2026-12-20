<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * A record as a print template sees it: `registro.campo` for a field,
 * `registro.cliente` for a "one" relation (another PrintRecord) and
 * `registro.lineas` for a "many" relation (a PrintCollection to loop over).
 *
 * The row it wraps already went through DataAccess, so it only holds what the
 * person printing can read; a field outside it is null here, which prints
 * empty. Related records are loaded the first time a template asks for them,
 * never up front.
 *
 * A Lista field gives its LABEL; the stored code is in `registro.raw.campo`.
 */
final class PrintRecord implements \ArrayAccess, \Stringable
{
    /** @var array<string, mixed> */
    private array $resolved = [];

    /** @param array<string, mixed> $row */
    public function __construct(
        private readonly string $type,
        private readonly EntityMeta $meta,
        private readonly array $row,
        private readonly PrintContext $context,
        private readonly int $depth,
    ) {
    }

    /** @return array<string, mixed> The stored values, as DataAccess returned them. */
    public function raw(): array
    {
        return $this->row;
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_string($offset) && ($offset === 'id' || $offset === 'raw'
            || $this->meta->fieldByLogicalName($offset) !== null
            || $this->meta->relation($offset) !== null);
    }

    public function offsetGet(mixed $offset): mixed
    {
        if (!is_string($offset)) {
            return null;
        }
        if (array_key_exists($offset, $this->resolved)) {
            return $this->resolved[$offset];
        }

        return $this->resolved[$offset] = $this->resolve($offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('A printed record is read-only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('A printed record is read-only.');
    }

    /** What `{{ registro.cliente }}` prints: the first list column of the record, or its id. */
    public function __toString(): string
    {
        foreach ($this->meta->layout->listFields as $name) {
            if (\Xplaya\Core\Access\RelatedPath::isPath($name)) {
                continue;
            }
            $value = $this->row[$name] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                return (string) $this[$name];
            }
        }

        $id = $this->row['id'] ?? '';

        return is_scalar($id) ? (string) $id : '';
    }

    private function resolve(string $name): mixed
    {
        $field = $this->meta->fieldByLogicalName($name);
        if ($field !== null) {
            return $this->fieldValue($field->logicalName, $field->type, $field->enumOptions, $field->enumSourceEntity);
        }
        if ($name === 'id') {
            return $this->row['id'] ?? null;
        }
        if ($name === 'raw') {
            return $this->row;
        }

        $relation = $this->meta->relation($name);
        if ($relation === null) {
            return null;
        }

        $id = $this->row['id'] ?? null;
        $id = is_scalar($id) ? (string) $id : null;

        return match ($relation->type) {
            RelationType::BelongsTo => $this->belongsTo($name, $relation->targetEntity),
            RelationType::HasOne => $id === null
                ? null
                : ($this->context->related($this->type, $id, $name, $relation->targetEntity, $this->depth + 1)[0] ?? null),
            RelationType::HasMany, RelationType::ManyToMany, RelationType::PolymorphicChildren => $id === null
                ? new PrintCollection([])
                : new PrintCollection($this->context->related($this->type, $id, $name, $relation->targetEntity, $this->depth + 1)),
            default => null,
        };
    }

    /**
     * @param array<int, \Xplaya\Core\Access\Meta\FieldEnumOption> $enumOptions
     */
    private function fieldValue(string $name, FieldType $type, array $enumOptions, ?string $enumSourceEntity): mixed
    {
        $value = $this->row[$name] ?? null;
        if ($value === null || $type !== FieldType::Enum || !is_scalar($value)) {
            return $value;
        }

        if ($enumSourceEntity !== null) {
            return $this->context->labelOf($enumSourceEntity, (string) $value, $this->depth + 1) ?? $value;
        }

        foreach ($enumOptions as $option) {
            if ($option->value === (string) $value) {
                return $option->label;
            }
        }

        return $value;
    }

    private function belongsTo(string $relationName, string $targetEntity): ?PrintRecord
    {
        $foreignKey = $this->row[$relationName . 'Id'] ?? null;
        if (!is_scalar($foreignKey) || (string) $foreignKey === '') {
            return null;
        }

        return $this->context->find($targetEntity, (string) $foreignKey, $this->depth + 1);
    }
}
