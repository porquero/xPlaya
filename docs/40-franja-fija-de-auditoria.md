# 40 — Franja fija de auditoría en la vista de detalle

## Pedido

En la vista de detalle de un registro, arriba a la derecha del `div.card`,
mostrar de forma fija (no configurable por administrador, a diferencia del
layout de docs/38/39): usuario asignado, quién creó el registro y cuándo,
quién lo modificó por última vez y cuándo, y a qué equipo(s) pertenece.
Estilo pedido explícitamente: texto plano, sin color de fondo, un
`<div>` por dato con la etiqueta en negrita y el valor en un `<span>`.

Cristian notó, correctamente, que ninguna tabla tiene una columna
`team_id` y pidió agregarla a todas las entidades — con la salvedad, dicha
en el mismo pedido, de que un registro puede pertenecer a más de un
equipo.

## Por qué no hace falta agregar ninguna columna

Esa salvedad es la respuesta: una columna `team_id` (escalar, un valor por
fila) no puede representar "más de un equipo" de entrada — haría falta una
tabla intermedia sí o sí. Y esa tabla **ya existe**: `xplaya_entity_team`
(`database/schema.sql` §3), genérica y compartida por toda entidad con
alcance de equipo (`entity_type`, `entity_id`, `team_id`), en vez de una
`account_team`/`contact_team`/`task_team` por entidad — decisión tomada
mirando el propio `Account.json` de EspoCRM, documentada ahí mismo en el
schema. `AccountDefinition`/`ContactDefinition`/`TaskDefinition` ya
declaran la relación `teams` (`ManyToMany`, `viaTable: 'entity_team'`), y
`DataAccess::relate()` ya sabe resolverla en general (`relateViaJunction()`)
— es la misma ruta que ya usa el picker de relacionados (docs/21) para
cualquier otra relación. Lo único que faltaba era mostrarla en el detalle:
nada de esto es una tabla o columna nueva, es un controlador que empieza a
llamar a algo que el motor ya sabía hacer.

## Qué se hizo

`Http\Controller\EntityDetailPageController` arma un array `audit` nuevo
que se pasa a la plantilla, con cinco piezas: `assignedUser`, `createdBy`,
`createdAt`, `modifiedBy`, `modifiedAt` y `teamsLabel`. Ninguna de las
cinco es una fuente de datos nueva:

- `assignedUserId`, `createdById`, `modifiedById`, `createdAt`,
  `modifiedAt` ya venían en `$row` (`DataAccess::find()`) desde antes de
  esta ronda — `createdById`/`createdAt`/`modifiedById`/`modifiedAt` son
  campos `FieldVisibility::System`, así que `RowMapper::toPayload()`
  siempre los incluye, ningún rol puede ocultarlos (misma regla que
  `id`/`deleted`); `assignedUserId` es `Standard`, sujeto a
  `role_permission_field` como cualquier otro campo de negocio - si no
  vino en `$row`, la línea entera se omite, el mismo criterio de siempre
  ("el layout nunca decide qué se oculta").
- `assignedUserId`/`createdById`/`modifiedById` son ids de `User`: se
  resuelven a un nombre con un `DataAccess::find('User', $id, $actor)` más
  — ni distinto ni más permisivo que cualquier otro `find()` — degradando
  al id crudo si este actor no puede leer `User` en absoluto (capturando
  `AccessException`, mismo criterio de "revelar lo mínimo" que
  `relatedSections()` ya usa para una relación fuera de alcance).
- Equipos: `DataAccess::relate($type, $id, 'teams', ...)`, la relación ya
  declarada. Una entidad que ni siquiera participa de `entity_team` (User,
  Team - ver `supportsTeamScope(): false` en sus definiciones) no muestra
  la línea; una que sí participa pero no tiene equipos asignados muestra
  "—", nunca una etiqueta vacía.

`entity/detail.html.twig` pinta la franja arriba del `<div class="card">`,
alineada a la derecha (`text-end`) y en `text-secondary` — texto liso, sin
ningún fondo ni borde, un `<div>` por dato exactamente con el formato
pedido (`<b>Etiqueta:</b> <span>valor</span>`). Cada línea se omite del
todo si su dato correspondiente es `null` - nunca aparece una etiqueta con
nada al lado.

## Qué falta para probarlo

Mismo estado que el resto de esta sesión: se verificó `php -l`, balance de
tags Twig y ausencia de referencias `docs/NN` fuera de `.md` — no se corrió
`phpunit`/`deptrac` real ni se probó en el navegador. Antes de darlo por
probado hace falta abrir el detalle de un Account/Contact/Task real y
confirmar: que el usuario asignado, quién creó/modificó y cuándo, y los
equipos aparecen donde corresponde; que un rol sin acceso a `User` (si
existe alguno configurado así) degrada al id en vez de romper la página; y
que una entidad sin `assignedUserId` ni equipos (como `User`/`Team`, si se
abre su propio detalle) no muestra ninguna línea de más.

## Qué queda fuera, a propósito

Tampoco se formatea `createdAt`/`modifiedAt` como fecha legible: se
imprime tal cual lo devuelve `RowMapper::cast()`, mismo criterio que el
resto de `detail.html.twig` ya usaba para cualquier otro campo `DateTime`
antes de esta ronda.

## Ajustes tras probarlo Cristian en vivo

Dos pedidos sobre la franja ya entregada:

1. **Una sola línea.** La franja pasó de un `<div>` apilado por dato a un
   único renglón (`d-flex flex-wrap justify-content-end`), y el orden
   dentro de "Creado"/"Modificado" se invirtió: antes era
   "Creado por: {nombre} - el: {fecha}", ahora es
   "Creado: {fecha} · {nombre}" — fecha primero, sin las etiquetas "por"/
   "el" que tenía la primera versión.

2. **"Usuario asignado" y "Equipos" pasan a ser editables** desde la
   propia franja, con permiso — lo que en la sección anterior quedaba
   "fuera, a propósito" para esta ronda. La pieza clave es que
   `DataAccess::create()`/`update()` YA sabían escribir los dos campos
   desde mucho antes de esta ronda (`extractTeams()`/`resolveTeams()`/
   `assertMayAssign()`/`gateway->replaceTeams()`) — es el mismo camino que
   el formulario de edición completo ya usa. Lo único nuevo es un atajo
   más corto hasta ese mismo `update()`, sin agregar autorización propia:

   - `EntityAssignController` (`POST /entities/{type}/{id}/assign`) llama
     a `update($type, $id, ['assignedUserId' => $valor], $actor)`.
     `assertMayAssign()` (`GlobalPermission::Assignment`) sigue siendo el
     único que decide si vale.
   - `EntityTeamsController` (`POST /entities/{type}/{id}/teams`) llama a
     `update($type, $id, ['teams' => $ids], $actor)` con la lista
     completa (reemplaza, no agrega — mismo criterio que
     `DataAccess::replaceTeams()` siempre tuvo). `resolveTeams()` sigue
     siendo el único que decide qué equipos entran, tirando
     `TeamOutOfScopeException` si el actor pide uno fuera de su alcance
     sin acceso `all`.

   En la franja, el lápiz junto a cada dato solo aparece si
   `EntityDetailPageController::auditInfo()` calcula que este actor puede
   editarlo (`canEditAssignment` = `editableFieldNames()` ya incluye
   `assignedUserId`; `canEditTeams` = la entidad participa de
   `entity_team`) — el botón nunca aparece como promesa de algo que el
   servidor va a rechazar igual, aunque el servidor sigue siendo quien
   decide en última instancia.

   El modal de "Cambiar usuario asignado" reutiliza el mismo buscador
   genérico (`relation-picker-search`, `/entities/{type}/picker`) que ya
   usa el picker de una sola selección de `_form_fields.html.twig`, pero
   sin su paso de "confirmar" — ahí ese paso hace falta porque el picker
   vive dentro del form grande de edición completo; acá el modal entero
   ya es la confirmación, así que clickear un resultado escribe el valor
   al toque (`data-single-immediate`, `app.js`) y "Guardar" es lo único
   que persiste. El modal de "Cambiar equipos" reutiliza el mismo
   mecanismo de "chips" que el panel de "Seleccionar registros
   relacionados", precargado con los equipos actuales del registro como
   chips ya removibles desde que se abre — a diferencia de ese panel (que
   solo agrega), acá enviar el form reemplaza la lista entera, así que lo
   que ya tenía el registro tiene que estar presente para no perderlo al
   guardar sin haber tocado nada.
