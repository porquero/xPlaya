# 14 — Entity Manager genérico (Twig)

Primer CRUD real con pantalla, sobre el mismo motor de permisos que ya
prueba `backend/tests/Integration` y la API JSON de docs/12. Decisión de
Cristian: "vamos con el entity manager", después de cerrar la ronda de
login (docs/13). Alcance y dos decisiones de diseño elegidas explícitamente
por él quedan en la sección 2.

## 1. Qué es

El equivalente humano, en Twig, de los cinco controladores JSON de
docs/12 §4 (`ListEntitiesController`, `FindEntityController`,
`CreateEntityController`, `UpdateEntityController`,
`DeleteEntityController`). Mismo principio: un controlador por caso de
uso, genérico sobre `EntityMeta` — no hay una plantilla ni una ruta por
entidad, `{type}` decide todo en tiempo de request.

Cinco controladores nuevos en `packages/xplaya-core/src/Http/Controller/`:

| Ruta | Controlador | Twin JSON (docs/12) |
|---|---|---|
| `GET /entities/{type}` | `EntityListPageController` | `ListEntitiesController` |
| `GET /entities/{type}/{id}` | `EntityDetailPageController` | `FindEntityController` |
| `GET`/`POST /entities/{type}/new` | `EntityCreatePageController` | `CreateEntityController` |
| `GET`/`POST /entities/{type}/{id}/edit` | `EntityEditPageController` | `UpdateEntityController` |
| `POST /entities/{type}/{id}/delete` | `EntityDeletePageController` | `DeleteEntityController` |

Todos pasan por el mismo `DataAccessInterface`, con el mismo actor
(`UserContextFactory::fromToken()`) que ya usa la API JSON y el dashboard.
El enmascarado por fila y por campo, el `teams` heredado en `create()`, el
soft delete — todo es exactamente lo que `DataAccess` ya hacía; esta ronda
no le agrega ni le cambia una línea. Lo nuevo es únicamente la capa Twig
encima.

Vistas en `packages/xplaya-core/src/Resources/views/entity/`: `list`,
`detail`, `new`, `edit`, y un parcial compartido `_form_fields.html.twig`
que `new` y `edit` incluyen para no duplicar el `<input>` por campo.

## 2. Decisiones de esta ronda (elegidas por Cristian)

Dos preguntas, ambas resueltas antes de escribir código:

1. **Alcance**: CRUD completo (lista, detalle, alta, edición, baja) en una
   sola ronda, no solo lectura. Account tiene pocos campos editables, así
   que el formulario es chico.
2. **`assignedUserId`**: un `<select>` real, poblado consultando
   `DataAccess->list('User', ...)` con el mismo actor — no una caja de
   texto con el id crudo. Ver `EntityFormFields` (sección 4) para qué pasa
   cuando el actor no tiene ningún acceso a `User` en absoluto.

La entidad de arranque es `Account`: es el ejemplo que corre por todo
docs/04 y docs/08, tiene los seis tipos de campo salvo `Enum`, el campo
sensible `creditLimit` (bueno para ver el enmascarado en pantalla), scope
de equipo, y `camila.soto@example.com` (role-admin) tiene acceso `all`
sobre ella en `seed_demo.sql` — se puede probar todo sin pelear con
permisos primero. El dashboard (docs/13) ahora linkea también a `Contact`
y `Task`, que usan el mismo motor sin cambio alguno.

## 3. Cómo se arman los formularios: optimista, no pre-validado

`EntityFormFields::build()` (`Http/EntityFormFields.php`) convierte
`detailFields` en una lista de inputs para Twig. Deliberadamente **no**
pregunta a `FieldSecurity` si el actor puede editar cada campo — eso
duplicaría, en la capa de presentación, una decisión que `DataAccess`
ya toma con más contexto en el momento de escribir. La ruta de escritura
(`create()`/`update()`, vía `RowMapper::toColumns()`) es la única
autoridad real: si un campo no es editable para este actor, la operación
entera se rechaza con `FieldNotAllowedException`, capturada en el
controlador (junto con el resto de `AccessException` — `AccessDenied`,
`AssignmentNotAllowed`, `TeamOutOfScope`) y mostrada como error en el
mismo formulario.

Consecuencia aceptada: un campo que el actor puede *leer* pero no
*editar* (una excepción declarada en `role_permission_field` con
`can_read=1, can_edit=0`) sí aparece como input en el formulario de
edición, y se rechaza recién al enviar. No es una fuga de seguridad — ese
mismo valor ya estaba en el payload que `find()` le mostró — pero sí una
UX imperfecta para ese caso, igual que el propio `CreateEntityController`
("the controller does not pre-validate the shape of the body at all").
Con los datos de `seed_demo.sql`, ningún rol queda en esa situación sobre
`Account` (las únicas excepciones declaradas son `can_read=0` de plano),
así que no se ve en la demo.

> **Actualización (docs/33):** esta sección describe el comportamiento original de esta ronda.
> Con la pantalla de administración de permisos (docs/32), un rol puede quedar en la situación de
> "puede leer pero no editar" con un click, y el reenvío automático del navegador convertía eso en
> un bug real: cualquier guardado del registro fallaba entero, tocara o no ese campo. Desde docs/33,
> `EntityFormFields` deja de ser optimista — consulta `DataAccess::editableFieldNames()`/
> `creatableFieldNames()` y muestra ese campo de solo lectura (sin `name`, nunca viaja en el POST) en
> vez de como input. El resto de esta sección (por qué el motor sigue siendo la única autoridad real,
> el resto de los widgets) sigue vigente.

Campos `System`/`Internal`/`Deprecated` nunca entran al formulario —
`id`, `createdAt`, `passwordHash` y compañía se filtran igual que en
`RowMapper::isSecurable()`.

`FieldType` → widget: `Text`→textarea, `Int`→number, `Decimal`→texto
(nunca `<input type=number>`: el navegador lo trataría como float y
redondearía plata silenciosamente, el mismo motivo por el que
`RowMapper::cast()` nunca convierte `Decimal`), `Bool`→checkbox,
`DateTime`→datetime-local, `Id`/`String`→texto. `Enum` también cae a
texto: no hay catálogo de valores en ningún lado del motor todavía
(`Admin\SchemaSynchronizer::UNSUPPORTED_FIELD_TYPES` lo dice
explícitamente) — hace falta esa pieza antes de que un `<select>` de
Enum tenga sentido. `Account`/`Contact`/`Task` alcanzan igual porque solo
`Task.status` y `User.userType` son Enum, y ninguno entra a este primer
formulario (Task no se tocó todavía más allá del link del dashboard).

`assignedUserId` es la única excepción por nombre (no por tipo): se
resuelve a un `<select>` de usuarios si `DataAccess->list('User', ...)`
devuelve algo, y a un input de texto si el rol del actor no tiene alcance
sobre `User` en absoluto (`role-sales-rep`, por ejemplo, no tiene ninguna
fila en `role_permission` para `User` — `list()` tira
`AccessDeniedException`, capturado para devolver `[]` en vez de romper el
formulario entero). Es el mismo tipo de caso especial por nombre de campo
que ya existe en `DataAccess` (herencia de scope propio,
`assertMayAssign()`) — no una convención nueva.

## 4. CSRF fuera del componente Form

Los cinco controladores nuevos no usan `Symfony\Component\Form` (serían
formularios HTML de mano, como el de login) así que el CSRF automático de
la firewall (que solo cubre `form_login`) no aplica. Cada uno valida a
mano con `CsrfTokenManagerInterface::isTokenValid()` contra un intent
propio (`xplaya_entity_create`, `xplaya_entity_edit`,
`xplaya_entity_delete`), generado en la plantilla con `csrf_token(...)`
—la misma función que ya usa `login.html.twig`, disponible desde que
`framework.csrf_protection: true` se prendió en la ronda anterior.

## 5. La colisión de rutas `/new` vs `/{id}`

`GET /entities/{type}/{id}` y `GET /entities/{type}/new` tienen la misma
forma (dos segmentos después de `/entities/{type}`) — un `{id}` sin
restricción hace match contra el literal `"new"` tan bien como contra un
id real. Los ids de este proyecto no tienen una forma fija que sirva de
`requirements` (docs/02 dice 17 caracteres aleatorios para producción,
pero `seed_demo.sql` usa ids cortos legibles a mano para el fixture), así
que la solución no es una regex sobre `{id}`. En cambio,
`EntityCreatePageController` declara `priority: 10` en su atributo
`#[Route]` — Symfony la evalúa antes que la de detalle sin importar el
orden en que el loader de atributos encuentre los archivos. `edit` y
`delete` no tienen este problema: al tener un tercer segmento literal
(`/edit`, `/delete`) nunca calzan contra el patrón de dos segmentos de
detalle.

## 6. Deliberadamente afuera de esta ronda

- **Relaciones** (`teams`, `contacts`, `tasks` de `Account`): ningún
  formulario las toca. `create()` hereda los equipos del actor si
  `teams` está ausente del payload (ya lo hacía `DataAccess`); `update()`
  los deja intactos. No hay UI para reasignar equipos ni para navegar
  `contacts`/`tasks` desde una cuenta — `RelationType`'s propio docblock
  ya marcaba esto como "para la futura Entity Manager UI".
- ~~Chequeo de "puede crear/editar/borrar" antes de mostrar el botón~~ —
  hecho (B003, docs/49): "Nuevo" se oculta sin permiso de Crear; "Editar"
  se oculta en el detalle sin permiso de Edit sobre ESA fila, y en la
  lista sin NINGÚN permiso de Edit sobre la entidad (una fila puntual
  fuera de alcance own/team sigue avisando recién al enviar ahí, a
  propósito — ver docs/49 para el porqué); "Eliminar" se oculta en el
  detalle sin permiso de Delete sobre esa fila. Nunca fue una brecha de
  seguridad — `find()`/`list()` ya filtraban qué se exponía — era una
  mejora de UX pendiente, ya resuelta.
- **i18n de etiquetas**: `EntityFormFields::humanize()` es un placeholder
  mecánico (`creditLimit` → "Credit limit"), no el sistema de diccionario
  de docs/04 §7 (que sigue sin construirse).
- **Confirmación de borrado**: un `confirm()` de JavaScript en el botón,
  nada más — sin modal propio.
- **Menú de navegación**: el dashboard linkea a mano a Account/Contact/Task
  (docs/13's plantilla); no hay una forma de listar "qué entidades
  existen" desde la UI todavía.

## 7. Verificación pendiente

No hay PHP en el entorno donde se escribió esto (ver docs/06) — todo lo
de esta ronda pasó `php -l` en un sandbox aparte pero nunca corrió contra
Symfony real. Falta que Cristian, contra su propio `xplaya-dev`:

1. `bin/console debug:router | grep entity` — confirmar que las cinco
   rutas nuevas existen y que `xplaya_entity_new` gana sobre
   `xplaya_entity_detail` para `/entities/Account/new` (sección 5).
2. Loguearse como `camila.soto@example.com` y recorrer
   `/entities/Account`: lista, ver un registro (`creditLimit` visible),
   crear uno nuevo con el selector de usuarios poblado, editarlo, y
   borrarlo.
3. Si hay otro usuario de prueba con un rol más acotado a mano (o se crea
   uno), confirmar que `creditLimit` no aparece en absoluto para
   `role-sales-rep`/`role-integration` (los dos con la excepción en
   `role_permission_field`), y que el selector de usuarios cae a texto
   libre para un rol sin acceso a `User`.
