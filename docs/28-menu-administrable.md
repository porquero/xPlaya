# docs/28 — Menú de navegación administrable

## Pedido

Cristian pidió una sección para administrar el menú de navegación: poder
mostrar/ocultar cualquier entidad del sistema, arrastrar los items para
reordenarlos "respetando lo que sean parte de un grupo" (los items de un
grupo también se pueden reordenar entre sí, pero nunca sacarse del grupo
arrastrando), y que el menú viva en una tabla de la base de datos en vez
de la lista fija que `_app_layout.html.twig` venía acumulando a mano desde
docs/14.

## Qué se construyó

**`xplaya_menu_item`** (`database/schema.sql` §9): una fila por item de
menú, con dos niveles nada más a propósito — un item `kind='group'` nunca
lleva `parent_id` (no hay grupos dentro de grupos; "Administración" es el
único que existe hoy), y un item `kind='entity'`/`'route'` vive en el
nivel superior (`parent_id NULL`) o dentro de UN grupo puntual. `kind`
determina qué más importa en la fila:

- `'group'` — solo `label_key`/`label_default`/`icon`.
- `'entity'` — `entity_type` obligatorio (lo que
  `EntityMetaProviderInterface` reconoce); `label_key`/`label_default` son
  el fallback si no hay traducción sembrada para `"{entity_type}.plural"`,
  mismo patrón que `_app_layout.html.twig` ya usaba a mano (docs/27).
- `'route'` — `route_name` obligatorio (una ruta de Symfony existente, sin
  parámetros dinámicos — "Inicio" y "Entidades" son los dos únicos casos
  hoy). `active_route_prefix` es opcional, para cuando la ruta activa
  tiene subrutas propias (como el detalle de esquema bajo "Entidades").

`requires_admin` repite `is_granted('ROLE_ADMIN')` en dato en vez de en
código — `Http\MenuBuilder` lo chequea a mano, fila por fila, al armar el
árbol (es el primer chequeo de `ROLE_ADMIN` de todo el motor que pasa por
PHP en vez de un `#[IsGranted]` en un controlador).

**Lectura/escritura** — `Access\Contract\MenuGatewayInterface` +
`Infrastructure\Persistence\PdoMenuGateway` (PDO liso, memoizado por
request, mismo patrón que `PdoLabelGateway`/`PdoPermissionGateway`):
`findTree(includeHidden)` arma el árbol completo (`$includeHidden=false`
descarta items ocultos ANTES de anidar — un grupo que se quedó sin hijos
visibles por eso no llega con `children` vacío, ver más abajo);
`setVisible()`; `reorder($parentId, $orderedIds)` — siempre un solo padre
a la vez, nunca mezcla niveles; `appendEntityItem($entityType)` — agrega
al final del nivel superior, visible, sin grupo.

**Resolución para el sidebar** — `Http\MenuBuilder` arma
`Http\Menu\MenuNode[]` a partir de `MenuGatewayInterface::findTree(false)`:
resuelve la etiqueta (`Http\Labels`), la URL (`Router`) y si está activo
(`RequestStack`, comparando `type`/`_route` contra la request actual —
misma lógica que `_app_layout.html.twig` calculaba a mano, item por item,
hasta docs/27). Acá también vive la única pieza de lógica nueva: un grupo
cuyos hijos quedaron TODOS ocultos, o todos detrás de un `ROLE_ADMIN` que
este usuario no tiene, desaparece entero — un desplegable vacío no tiene
sentido. `Http\Twig\MenuExtension` expone todo esto como `main_menu()`;
`_app_layout.html.twig` ya no tiene ningún link escrito a mano, solo
itera ese árbol (dos niveles: `{% for item in main_menu() %}` y, si
`item.kind == 'group'`, un segundo `{% for child in item.children %}`
adentro del mismo dropdown que ya existía desde la sesión anterior).

**Pantalla de administración** — `GET /admin/menu`
(`MenuAdminListController`, gateada por `ROLE_ADMIN` igual que
`/admin/schema/entities`, no por el motor de permisos por fila/campo):
lista TODO (`includeHidden: true`) en dos niveles de `<ul>` con
`list-group`. Cada fila tiene un interruptor mostrar/ocultar
(`POST /admin/menu/{id}/toggle-visible`, form+CSRF+redirect, mismo patrón
que el toggle de "personalizable" de docs/18) y un ícono de agarre para
arrastrar.

**Arrastrar y soltar** — SortableJS (`bin/console importmap:require
sortablejs`, sin Node/npm, mismo mecanismo que Tabler — docs/15 §2), una
instancia por cada `[data-menu-sortable]`: la lista de nivel superior y
una por cada grupo. Nunca comparten `group` de SortableJS a propósito —
es lo que impide soltar un item adentro de la lista equivocada, que es
exactamente "respetar que sean parte de un grupo": un grupo se mueve
entero entre el resto de nivel superior (su `<ul>` de hijos vive DENTRO
del mismo `<li>` que la fila del grupo, así viajan juntos al arrastrar),
pero sus items de adentro solo se reordenan entre sí. `handle:
'.menu-drag-handle'` evita que SortableJS confunda la lista de nivel
superior con la lista anidada de un grupo al arrastrar su fila. Al soltar,
`POST /admin/menu/reorder` (JSON, CSRF en el body) persiste el nuevo
orden — el controlador nunca confía en que el cliente mandó exactamente
el mismo conjunto de ids que ese padre ya tenía; un conjunto distinto
(bug del JS, o alguien pegando un fetch a mano) se rechaza entero antes
de tocar la base.

**Entidad nueva ⇒ item de menú nuevo** — `SchemaSynchronizer::createEntity()`
llama a `MenuGatewayInterface::appendEntityItem($name)` al final, mismo
espíritu que docs/22 (permisos por defecto) y docs/23 (campos
`name`/`detail`): antes de esta ronda, una entidad creada por el Entity
Manager no aparecía en ningún lado de la navegación — había que conocer
la URL a mano. Ahora nace visible, al final del nivel superior; un
administrador la puede mover a un grupo o esconder después desde
`/admin/menu`.

## Decisiones que tomé sin consultar (avisando acá)

- **Dos niveles nada más, sin "crear grupo nuevo" desde la UI.** Cristian
  pidió mostrar/ocultar y reordenar, no un constructor de menús — la
  pantalla de admin no permite crear un grupo, mover un item ENTRE grupos,
  ni anidar un grupo dentro de otro. Si hace falta un segundo grupo (o
  mover algo de/hacia "Administración"), por ahora es un INSERT/UPDATE a
  mano sobre `xplaya_menu_item`, igual que ya se hace hoy con
  `xplaya_label`.
- **El ícono y la traducción de un item nuevo no son editables desde
  `/admin/menu`** — esa pantalla solo tiene el interruptor y el arrastre.
  Una entidad auto-agregada por `createEntity()` nace con el ícono
  genérico `article` y la etiqueta `"{Entity}.plural"`/`"{Entity}s"`; para
  cambiar cualquiera de las dos hace falta un `UPDATE xplaya_menu_item` a
  mano (el ícono) o una fila en `xplaya_label` (el texto, ya administrable
  desde el navegador por docs/27).
- **`requires_admin` no es editable desde la UI tampoco** — mismo motivo,
  fuera del alcance pedido. Un `UPDATE` a mano lo cambia si hace falta.

## Qué falta

Crear/borrar grupos y mover items entre ellos desde la UI (hoy es SQL a
mano); editar ícono/etiqueta/`requires_admin` de un item desde
`/admin/menu` en vez de por SQL o desde `/entities/Label`; un item de menú
para una entidad que se borra o pierde su tabla no se limpia solo (no hay
"borrar entidad" todavía en el Entity Manager, así que tampoco hizo falta
resolver este caso).
