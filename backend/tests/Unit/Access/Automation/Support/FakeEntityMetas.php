<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation\Support;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * The small sales-and-stock model the automation tests share:
 *
 *   Venta (estado, aprobada, total, nota) --< VentaLinea (productoId, cantidad) >-- Producto (stock)
 *   Venta --< Salida (ventaId, estado)
 *   Venta >-- Cliente (ultimaCompra)
 *
 * Inventory is only the example that makes the rules easy to read; the engine
 * knows nothing about it.
 */
final class FakeEntityMetas implements EntityMetaProviderInterface
{
    /** @var array<string, EntityMeta> */
    private array $metas = [];

    public static function standard(): self
    {
        $self = new self();

        $self->add('Venta', ['estado' => FieldType::String, 'aprobada' => FieldType::Bool, 'total' => FieldType::Decimal, 'nota' => FieldType::String, 'clienteId' => FieldType::Id], [
            new RelationDefinition('lineas', RelationType::HasMany, 'VentaLinea'),
            new RelationDefinition('salidas', RelationType::HasMany, 'Salida'),
            new RelationDefinition('cliente', RelationType::BelongsTo, 'Cliente'),
            new RelationDefinition('padre', RelationType::LinkParent, '*'),
        ]);
        $self->add('VentaLinea', ['ventaId' => FieldType::Id, 'productoId' => FieldType::Id, 'cantidad' => FieldType::Decimal], [
            new RelationDefinition('venta', RelationType::BelongsTo, 'Venta'),
            new RelationDefinition('producto', RelationType::BelongsTo, 'Producto'),
        ]);
        $self->add('Producto', ['name' => FieldType::String, 'stock' => FieldType::Decimal], []);
        $self->add('Salida', ['ventaId' => FieldType::Id, 'estado' => FieldType::String, 'nota' => FieldType::String], [
            new RelationDefinition('venta', RelationType::BelongsTo, 'Venta'),
        ]);
        $self->add('Cliente', ['name' => FieldType::String, 'ultimaCompra' => FieldType::String], []);
        $self->add('Parametro', ['clave' => FieldType::String, 'valor' => FieldType::String], []);
        $self->add('Task', ['name' => FieldType::String, 'action' => FieldType::String, 'status' => FieldType::String, 'parentType' => FieldType::String, 'parentId' => FieldType::Id, 'assignedUserId' => FieldType::Id, 'respuesta' => FieldType::String], [
            new RelationDefinition('parent', RelationType::LinkParent, '*'),
        ]);

        return $self;
    }

    public function addMeta(EntityMeta $meta): void
    {
        $this->metas[$meta->name] = $meta;
    }

    /**
     * @param array<string, FieldType> $fields
     * @param array<int, RelationDefinition> $relations
     */
    public function add(string $name, array $fields, array $relations): void
    {
        $definitions = [new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false)];
        foreach ($fields as $logical => $type) {
            $definitions[] = new FieldDefinition($logical, strtolower($logical), $type);
        }

        $this->metas[$name] = new EntityMeta(
            name: $name,
            table: strtolower($name),
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: $definitions,
            relations: $relations,
            layout: new Layout(listFields: ['id'], detailFields: ['id']),
        );
    }

    public function get(string $entityType): EntityMeta
    {
        return $this->metas[$entityType] ?? throw new \LogicException("unknown entity {$entityType}");
    }

    public function has(string $entityType): bool
    {
        return isset($this->metas[$entityType]);
    }

    public function all(): array
    {
        return $this->metas;
    }

    public function invalidate(): void
    {
    }
}
