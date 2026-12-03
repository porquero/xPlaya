<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema\Definition;

use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Schema\EntityDefinition;

/**
 * Etiquetas administrables desde el CRUD generico, igual que Role: una
 * entidad definida en codigo, sin relaciones, expuesta por
 * las mismas pantallas List/Detail/New/Edit que cualquier entidad de
 * negocio - sin escribir una pantalla propia.
 *
 * Cada fila resuelve UNA clave para UN locale. `labelKey` sigue la
 * convencion de Http\Labels: el nombre de entidad a secas ('Account') para
 * el singular, '{Entity}.plural' para el plural, y '{Entity}.{field}' para
 * un campo o relacion puntual ('Account.creditLimit'). Administrar una
 * traduccion, agregar un idioma nuevo, o usar una palabra distinta para el
 * mismo concepto segun el rubro del cliente ("Descripcion/Detalle,
 * Cuenta/Cliente") es todo la misma operacion: crear o editar una fila
 * aca, sin tocar codigo ni redeployar - algo que antes quedaba pendiente
 * como "no hay resolucion todavia".
 */
final class LabelDefinition extends EntityDefinition
{
    public function name(): string
    {
        return 'Label';
    }

    public function table(): string
    {
        return 'label';
    }

    public function fields(): array
    {
        return [
            new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
            new FieldDefinition('labelKey', 'label_key', FieldType::String, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('locale', 'locale', FieldType::String, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('label', 'label', FieldType::String, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('createdAt', 'created_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('modifiedAt', 'modified_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('deleted', 'deleted', FieldType::Bool, FieldVisibility::System, nullable: false),
        ];
    }

    public function supportsOwnScope(): bool
    {
        return false;
    }

    public function supportsTeamScope(): bool
    {
        return false;
    }

    public function layout(): Layout
    {
        return new Layout(
            listFields: ['labelKey', 'locale', 'label'],
            // createdAt/modifiedAt no van acá - la franja fija de
            // auditoría ya los muestra arriba del detalle,
            // repetirlos acá era un duplicado literal.
            detailFields: ['labelKey', 'locale', 'label'],
        );
    }

    /**
     * Sobrescribe el default de EntityDefinition::searchFields()
     * ('name'/'description'/'firstName'/'lastName') porque Label no tiene
     * NINGUNO de esos cuatro campos - sin esto, el cuadro de busqueda de
     * /entities/Label descartaba cualquier término en silencio (nunca
     * comparaba contra ninguna columna real, así que devolvía todo sin
     * filtrar) en vez de buscarlo contra lo único que tiene sentido acá:
     * la clave (`labelKey`, para encontrar 'Vendor.taxId' a mano) y el
     * texto (`label`, para encontrar "Proveedor").
     *
     * @return array<int, string>
     */
    public function searchFields(): array
    {
        return ['labelKey', 'label'];
    }

    /**
     * (B039) Pedido de Cristian, verbatim, como ejemplo de esta feature:
     * una fila de Label es una traducción - no hay nada que "ver" en el
     * detalle de solo lectura que el formulario de edición no muestre ya,
     * así que el listado manda directo ahí.
     */
    public function editableByDefault(): bool
    {
        return true;
    }

    /**
     * Una fila de Label es una traducción: no tiene historia que contar.
     */
    public function recordsHistory(): bool
    {
        return false;
    }
}
