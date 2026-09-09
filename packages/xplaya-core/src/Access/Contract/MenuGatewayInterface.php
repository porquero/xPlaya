<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Fuente del menu de navegacion: que aparece en el sidebar, en
 * que orden, agrupado como que, visible u oculto - todo editable desde
 * /admin/menu sin tocar _app_layout.html.twig ni redesplegar. Reemplaza la
 * lista fija que esa plantilla tenia hasta ahora (que se fue completando a
 * mano, item por item).
 *
 * Esta version (B010) agrega lo que antes quedaba como "SQL a mano": crear un
 * grupo, editar la etiqueta/icono/requiresAdmin de cualquier item, borrar
 * un item, y mover un item 'entity'/'route' entre grupos. Sin validacion
 * de negocio en este puerto - Admin\MenuAdministrator es quien valida
 * antes de llamar a estos metodos, mismo criterio que el resto del motor.
 *
 * Dos niveles nada mas, a proposito (ver database/schema.sql §9): un item
 * kind='group' nunca lleva parentId (no hay grupos dentro de grupos), y un
 * item 'entity'/'route'/'link' vive en el nivel superior (parentId null) o
 * dentro de UN grupo puntual. Arrastrar-y-soltar en la pantalla de admin
 * nunca mueve un item de un grupo a otro - solo reordena dentro de la
 * misma lista (nivel superior, o los hijos de un grupo puntual) -, asi que
 * el contrato lo refleja: reorder() siempre recibe un solo $parentId y la
 * lista completa de sus hijos directos. moveToGroup() es el
 * unico metodo que sí cambia el padre de un item, y solo para 'entity'/
 * 'route'/'link' - un 'group' nunca se mueve.
 *
 * 'link' es un cuarto 'kind': una URL cualquiera, interna
 * (empieza con "/") o externa ("http(s)://..."), que no corresponde a
 * ninguna entidad ni ruta de Symfony - la clave 'url' (nueva en esta
 * ronda) es la unica que le importa a este kind, mismo espiritu que
 * entityType/routeName le importan solo a 'entity'/'route'.
 *
 * Cada fila del arbol trae estas claves (todas presentes siempre, aunque
 * varias queden en null segun el 'kind' - ver el docblock de
 * database/schema.sql §9 para que combinacion aplica a cada uno):
 *   id, parentId, kind ('group'|'entity'|'route'|'link'), entityType,
 *   routeName, activeRoutePrefix, url, labelKey, labelDefault, icon,
 *   requiresAdmin (bool), visible (bool), sortOrder (int), children (mismo
 *   shape, list, solo no vacio para 'group').
 *
 * @phpstan-type MenuRow array{
 *     id: string,
 *     parentId: string|null,
 *     kind: string,
 *     entityType: string|null,
 *     routeName: string|null,
 *     activeRoutePrefix: string|null,
 *     url: string|null,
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
     * nueva no nazca invisible en la navegacion (mismo espiritu que se
     * aplica a los permisos por defecto y a los campos name/detail de una
     * entidad nueva). labelKey/labelDefault siguen la misma convencion que
     * Http\Labels ya usa para el resto del menu ("{entityType}.plural").
     */
    public function appendEntityItem(string $entityType): void;

    /**
     * Crea un grupo nuevo (kind='group'), al final del nivel superior,
     * visible (B010). labelKey se genera aca mismo
     * ('MenuGroup.' + id) porque un grupo nuevo no tiene, a diferencia de
     * una entidad, una convencion de la que heredarlo (Http\Labels no
     * tiene un "group.plural" del que tirar) - es un id estable y sin
     * colision posible, y no se vuelve a tocar despues (mismo criterio de
     * regla 11: labelKey es la identidad de la fila en xplaya_label,
     * nunca se edita).
     *
     * Sin validacion aca - MenuAdministrator valida etiqueta/icono no
     * vacios antes de llegar a este gateway (mismo criterio que el resto
     * del motor, ver PermissionAdministrator).
     */
    public function createGroup(string $labelDefault, string $icon, bool $requiresAdmin): void;

    /**
     * Crea un link personalizado nuevo (kind='link'), al final del nivel
     * superior, visible. labelKey se genera igual que en
     * createGroup() ('MenuLink.' + id) - un link tampoco tiene una
     * convencion de la que heredarlo.
     *
     * Sin validacion aca - MenuAdministrator valida etiqueta/icono/url
     * antes de llegar a este gateway (mismo criterio que createGroup()).
     */
    public function createLink(string $labelDefault, string $icon, bool $requiresAdmin, string $url): void;

    /**
     * Los campos de presentacion que un item ya creado puede seguir
     * cambiando sin afectar su identidad (mismo criterio que
     * regla 11 aplica a un campo de entidad): nunca kind,
     * parentId (ver moveToGroup() para eso), entityType/routeName ni
     * labelKey se tocan aca. $url es la unica excepcion: se
     * escribe solo cuando no es null (el llamador - MenuAdministrator -
     * nunca lo pasa para un item que no sea 'link'), dejando la columna
     * `url` de cualquier otro kind sin tocar.
     */
    public function updateItem(string $id, string $labelDefault, string $icon, bool $requiresAdmin, ?string $url = null): void;

    /**
     * Borrado logico (regla 9) de una fila puntual - nunca cascada.
     * Un grupo con hijos no deberia llegar aca
     * (MenuAdministrator lo bloquea antes, ver su docblock para el
     * porque), pero este metodo en si no lo vuelve a chequear - confia en
     * quien lo llama, igual que el resto del motor.
     */
    public function delete(string $id): void;

    /**
     * Cambia el padre de un item 'entity'/'route'/'link' (nunca un
     * 'group' - eso lo valida MenuAdministrator: dos niveles
     * nada mas) y lo agrega al final de la lista de hijos de $groupId
     * (null = nivel superior).
     */
    public function moveToGroup(string $id, ?string $groupId): void;
}
