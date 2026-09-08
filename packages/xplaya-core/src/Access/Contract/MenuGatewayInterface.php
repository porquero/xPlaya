<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Fuente del menu de navegacion (docs/28): que aparece en el sidebar, en
 * que orden, agrupado como que, visible u oculto - todo editable desde
 * /admin/menu sin tocar _app_layout.html.twig ni redesplegar. Reemplaza la
 * lista fija que esa plantilla tenia hasta ahora (docs/14 a docs/27 la
 * fueron llenando a mano, item por item).
 *
 * Dos niveles nada mas, a proposito (ver database/schema.sql §9): un item
 * kind='group' nunca lleva parentId (no hay grupos dentro de grupos), y un
 * item 'entity'/'route' vive en el nivel superior (parentId null) o dentro
 * de UN grupo puntual. Arrastrar-y-soltar en la pantalla de admin nunca
 * mueve un item de un grupo a otro - solo reordena dentro de la misma
 * lista (nivel superior, o los hijos de un grupo puntual) -, asi que el
 * contrato lo refleja: reorder() siempre recibe un solo $parentId y la
 * lista completa de sus hijos directos.
 *
 * Cada fila del arbol trae estas claves (todas presentes siempre, aunque
 * varias queden en null segun el 'kind' - ver el docblock de
 * database/schema.sql §9 para que combinacion aplica a cada uno):
 *   id, parentId, kind ('group'|'entity'|'route'), entityType, routeName,
 *   activeRoutePrefix, labelKey, labelDefault, icon, requiresAdmin (bool),
 *   visible (bool), sortOrder (int), children (mismo shape, list, solo no
 *   vacio para 'group').
 *
 * @phpstan-type MenuRow array{
 *     id: string,
 *     parentId: string|null,
 *     kind: string,
 *     entityType: string|null,
 *     routeName: string|null,
 *     activeRoutePrefix: string|null,
 *     labelKey: string,
 *     labelDefault: string,
 *     icon: string,
 *     requiresAdmin: bool,
 *     visible: bool,
 *     sortOrder: int,
 *     children: list<mixed>,
 * }
 */
interface MenuGatewayInterface
{
    /**
     * El arbol completo, ordenado por sortOrder en cada nivel (los hijos
     * de un grupo bajo su clave 'children'). $includeHidden=false (el
     * render del sidebar, Http\MenuBuilder) descarta visible=false ANTES
     * de armar el arbol - un grupo cuyos hijos quedaron todos ocultos por
     * eso no aparece con 'children' vacio, quien arma el arbol no tiene
     * que repetir ese chequeo. $includeHidden=true (la pantalla de admin)
     * trae todo lo no borrado, oculto o no.
     *
     * @return list<MenuRow>
     */
    public function findTree(bool $includeHidden): array;

    /**
     * Una fila puntual, plana (sin anidar hijos) - para confirmar que un
     * id existe antes de tocarlo. Null si no existe o esta borrada.
     *
     * @return MenuRow|null
     */
    public function findById(string $id): ?array;

    public function setVisible(string $id, bool $visible): void;

    /**
     * Aplica el nuevo orden 0..n-1 a los hijos DIRECTOS de $parentId (null
     * = nivel superior). Quien llama es responsable de confirmar que
     * $orderedIds es exactamente el mismo conjunto que esos hijos ya
     * tenian, en el orden nuevo (MenuAdminReorderController lo valida
     * antes de llegar aca) - esta capa no agrega ni saca filas, solo
     * reescribe sort_order para los ids que le pasan.
     *
     * @param list<string> $orderedIds
     */
    public function reorder(?string $parentId, array $orderedIds): void;

    /**
     * Agrega $entityType al final del nivel superior, visible, sin grupo -
     * lo que SchemaSynchronizer::createEntity() llama para que una entidad
     * nueva no nazca invisible en la navegacion (docs/28, mismo espiritu
     * que docs/22 con permisos por defecto y docs/23 con los campos
     * name/detail). labelKey/labelDefault siguen la misma convencion que
     * Http\Labels ya usa para el resto del menu ("{entityType}.plural").
     */
    public function appendEntityItem(string $entityType): void;
}
