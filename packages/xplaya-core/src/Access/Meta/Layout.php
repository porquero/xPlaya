<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Which fields a list view and a detail view show, and in what order -
 * the "Layout" quarter of Cristian's Clase/Modelo/Layout/i18n proposal.
 * Field order here is display order, not a security
 * decision: a logical name appearing in a layout is still subject to
 * FieldSecurity, so an actor without read access to a field simply never
 * sees it rendered in that slot - the layout does not grant access.
 *
 * $smallListFields/$smallDetailFields (B041, pedido de Cristian: "layout/
 * smallList... la que se muestra en la vista de la entidad Padre" /
 * "layout/smallDetail... el modal para crear o editar") son la RAW
 * declaracion opcional de una *Definition de codigo - null (el default,
 * lo que trae cada Definition existente sin tocar) deja que
 * EntityMeta::DEFAULT_SMALL_FIELDS resuelva el default automatico, ver su
 * docblock. A diferencia de $listFields/$detailFields (siempre
 * obligatorios, siempre ya resueltos) estos dos SIEMPRE quedan crudos acá
 * - la resolucion final (EntityMeta::$smallListFields,
 * EntityMeta::$smallDetailLayout) vive en EntityMeta porque es el unico
 * que tiene $fields a mano para filtrar el default contra lo que la
 * entidad realmente tiene.
 */
final class Layout
{
    /**
     * @param array<int, string> $listFields Logical field names, in order
     * @param array<int, string> $detailFields Logical field names, in order
     * @param ?array<int, string> $smallListFields Logical field names, en
     *        orden, para la tabla compacta de esta entidad cuando aparece
     *        como HIJO en la vista de un padre. null (default) deja que
     *        EntityMeta resuelva EntityMeta::DEFAULT_SMALL_FIELDS filtrado
     *        contra los campos reales de la entidad.
     * @param ?array<int, string> $smallDetailFields Logical field names
     *        para el formulario compacto del modal de crear/editar un hijo
     *        desde la vista del padre - una fila, un campo, ancho completo
     *        (Access\Meta\DetailLayout::fallbackFromFieldNames()). null
     *        (default) misma resolucion que $smallListFields de arriba.
     * @param array<string, string> $listColumnWidths (pedido de Cristian,
     *        con capturas: la cabecera/fila de columnas iguales ("como
     *        grilla") no alcanzaba - EspoCRM resuelve esto con un ancho
     *        explícito en % o px por columna, configurable en
     *        layout/list) Nombre lógico de campo => ancho CSS literal
     *        ("120px", "20%"), SOLO para los campos de $listFields que
     *        tienen un ancho explícito guardado - un campo ausente de este
     *        mapa reparte el espacio sobrante proporcionalmente (fallback
     *        de siempre, sin este pedido). Default `[]` (ninguna columna
     *        con ancho explícito) para toda entidad que nunca pasó por
     *        SchemaEntityLayoutListPageController - a diferencia de
     *        $smallListFields/$smallDetailFields de arriba, esto NO
     *        necesita ninguna resolución en EntityMeta: un ancho ausente
     *        simplemente no es un error, así que este mapa se consume
     *        directo desde acá ($meta->layout->listColumnWidths), nunca
     *        desde una propiedad espejo en EntityMeta.
     * @param array<string, string> $smallListColumnWidths Mismo mecanismo
     *        que $listColumnWidths de arriba, pero para los campos de
     *        EntityMeta::$smallListFields (layout/small-list) - consumido
     *        por EntityDetailPageController::relatedSections() (la tabla
     *        compacta del hijo) y por EntityPickerSearchController (el
     *        picker de registros relacionados (B041)).
     */
    public function __construct(
        public readonly array $listFields,
        public readonly array $detailFields,
        public readonly ?array $smallListFields = null,
        public readonly ?array $smallDetailFields = null,
        public readonly array $listColumnWidths = [],
        public readonly array $smallListColumnWidths = [],
    ) {
    }
}
