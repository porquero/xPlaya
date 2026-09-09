# docs/34 — Crear/borrar grupos y mover items de menú (B010)

## Pedido

Backlog B010: "Menú | Crear/borrar grupos, mover items entre grupos,
editar ícono/etiqueta/requires_admin (hoy SQL a mano) | docs/28". Esto es
literalmente lo que docs/28 había dejado anotado en su sección "Qué
falta": la pantalla `/admin/menu` (docs/28) sabía mostrar/ocultar y
reordenar arrastrando, pero crear un grupo nuevo, borrar cualquier item,
moverlo entre grupos, o cambiarle el ícono/etiqueta/`requires_admin`
necesitaba un `INSERT`/`UPDATE` a mano sobre `xplaya_menu_item`.

## Qué se construyó

**`Admin\MenuAdministrator`** — clase de negocio nueva, mismo molde que
`Admin\PermissionAdministrator` (docs/32): cero imports de Symfony
(regla 13), solo depende de `MenuGatewayInterface`, valida antes de
llamar al gateway, y usa `\InvalidArgumentException` para rechazos de
validación y `\LogicException` para "ese id no existe" (los controladores
mapean esto último a `NotFoundHttpException`, igual que el resto del
motor). Cuatro métodos:

- `createGroup($labelDefault, $icon, $requiresAdmin)` — rechaza etiqueta
  o ícono vacíos; el resto (labelKey, sortOrder, visible=true) lo decide
  el gateway.
- `updateItem($id, $labelDefault, $icon, $requiresAdmin)` — los tres
  únicos campos que un item ya creado puede seguir cambiando sin afectar
  su identidad (mismo criterio que regla 11 aplica a un campo de entidad,
  docs/30): nunca `kind`, `parentId` (para eso está `moveToGroup()`),
  `entityType`/`routeName` ni `labelKey`.
- `delete($id)` — borrado lógico (regla 9), con una excepción explícita
  respecto del criterio de docs/30 (ver más abajo).
- `moveToGroup($id, $groupId)` — `$groupId = null` vuelve el item al
  nivel superior; rechaza mover un `'group'` (docs/28: dos niveles nada
  más, un grupo siempre vive arriba) y rechaza un `$groupId` que no
  exista o que no sea un grupo.

Deliberadamente NO cubre `setVisible()`/`reorder()` (docs/28): esos dos
ya eran gateway puro sin ninguna validación de negocio que centralizar —
`MenuAdminToggleVisibleController` y `MenuAdminReorderController` siguen
hablándole directo a `MenuGatewayInterface`, tocar código andando y
probado por pura simetría arquitectónica no valía el riesgo para esta
ronda.

**`MenuGatewayInterface`/`PdoMenuGateway`** — cuatro métodos nuevos que
reflejan uno a uno los de `MenuAdministrator`, más un helper privado
compartido `nextSortOrder(?parentId)` (el "próximo lugar libre al final
de los hijos de este padre") que ahora usan `appendEntityItem()`,
`createGroup()` y `moveToGroup()` — antes de esta ronda `appendEntityItem()`
tenía ese cálculo repetido inline; acá, a diferencia del criterio de
docs/32/33 (donde dos cálculos que se PARECEN se duplican a propósito por
ser independientes), es literalmente el mismo cálculo tres veces, así que
compartirlo es lo correcto.

**Cuatro controladores nuevos**, todos `ROLE_ADMIN`, todos con su propio
token CSRF:

- `POST /admin/menu/groups` (`MenuAdminCreateGroupController`) — crea un
  grupo. Post/redirect/get con flash de éxito o error, mismo patrón que
  `PermissionMatrixSaveController` (docs/32) — un formulario de dos
  campos y un checkbox no justifica una página propia.
- `GET/POST /admin/menu/{id}/edit` (`MenuAdminEditItemController`) —
  única pantalla nueva de verdad: muestra `kind`/`entityType` o
  `routeName`/`labelKey` de solo lectura arriba (regla 11 en la propia
  UI) y un formulario para etiqueta/ícono/`requires_admin`, re-renderizado
  con el error si la validación falla (mismo patrón que
  `SchemaEditFieldPageController`, docs/30).
- `POST /admin/menu/{id}/delete` (`MenuAdminDeleteController`) — confirma
  en el navegador (`confirm()`) antes de mandar el form; un rechazo de
  `MenuAdministrator` (grupo con hijos) vuelve como flash de error, no
  como 500.
- `POST /admin/menu/{id}/move` (`MenuAdminMoveController`) — lo dispara
  el `<select>` de "mover a grupo" de cada fila (`onchange`, mismo
  espíritu que el interruptor de mostrar/ocultar), sin fetch propio.

**Plantilla `admin/menu/list.html.twig`** — se agregó una tarjeta "Nuevo
grupo" arriba de la lista, y un macro `item_actions(item, groups)` al
lado del interruptor de cada fila: el `<select>` de "mover a grupo" (solo
para items que no son `'group'` — un grupo nunca se mueve), el link
Editar, y el form de Borrar con confirmación. La lista de grupos para el
`<select>` se arma con un `{% set %}` + `merge` en vez de un filtro con
arrow function, para no depender de qué versión de Twig esté instalada.
Nueva plantilla `admin/menu/item_edit.html.twig` para el formulario de
edición, mismo esqueleto que `admin/schema/field_edit.html.twig`
(docs/30).

**Tests** — `MenuAdministrationTest` (integración, contenedor + base
real) suma 14 casos nuevos a los 5 que ya tenía: crear grupo (éxito,
etiqueta vacía, ícono vacío), editar (éxito sin tocar la identidad,
etiqueta vacía, id inexistente), borrar (marca `deleted`, desaparece de
ambos árboles; grupo con hijos rechazado y sigue intacto; grupo vaciado sí
se puede borrar), y mover (a un grupo, de vuelta al nivel superior, mover
un grupo rechazado, grupo destino inexistente rechazado, destino que no
es grupo rechazado). `test.xplaya.menu_administrator` es el alias nuevo
en `backend/config/packages/test/services.yaml` (mismo patrón que
`test.xplaya.permission_administrator`, docs/32) para que el test pueda
pedirle al contenedor la clase concreta.

## Decisiones que tomé sin consultar (avisando acá)

- **Borrar un grupo con hijos está bloqueado, a diferencia del criterio
  general de docs/30.** docs/30 documentó a propósito un borrado "sin
  bloqueo y sin cascada": borrar un campo o una relación deja huérfana
  cualquier referencia, confiando en que el código que la usa degrada
  bien (un id crudo, un 404 al hacer clic). Ese criterio NO se sostiene
  acá: un item de menú cuyo `parent_id` apunta a un grupo ya borrado
  desaparece de TODOS lados — del sidebar (`Http\MenuBuilder`) y de la
  propia pantalla de administración (`PdoMenuGateway::nest()` solo
  desciende a los hijos de un grupo que sigue estando entre las filas no
  borradas) — sin que quede ninguna forma de moverlo, editarlo o
  volverlo a borrar desde la UI: quedaría en la base para siempre, sin
  que nadie lo vea. Es un fallo peor que el de docs/30 (invisible en vez
  de degradado-pero-visible), así que acá `MenuAdministrator::delete()`
  rechaza borrar un `'group'` que todavía tiene hijos — hay que moverlos
  o borrarlos primero.
- **El `labelKey` de un grupo nuevo se genera como `'MenuGroup.' + id`.**
  Una entidad nueva hereda la convención `"{entityType}.plural"`
  (`Http\Labels`); un grupo no tiene de dónde heredar una convención
  parecida (no existe un `"group.plural"`), así que se generó un id
  estable y sin colisión posible en el momento de creación, y —mismo
  criterio que regla 11 con `labelKey`— nunca se vuelve a tocar después.
- **La lista de grupos para el `<select>` de "mover a grupo" se calcula
  en la propia plantilla**, filtrando `items` (que ya trae todo con
  `includeHidden: true`) a mano con un `{% set %}` + `merge` en un loop,
  en vez de pasarla ya armada desde `MenuAdminListController` o usar un
  filtro de array con arrow function — así no depende de la versión de
  Twig instalada ni agrega una consulta extra al controlador existente.

## Qué falta

Un item de menú para una entidad que se borra sigue sin limpiarse solo
(sigue sin existir "borrar entidad" en el Entity Manager, así que este
caso sigue sin aplicar). Mover un `'group'` dentro de otro grupo sigue
sin ser posible — docs/28 fijó dos niveles nada más a propósito, y esta
ronda no lo cambia.
