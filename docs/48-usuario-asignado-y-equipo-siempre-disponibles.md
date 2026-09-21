# 48 — Usuario asignado y equipo siempre disponibles en entidades de negocio

## Pedido

"Todos los registros deben tener el campo usuario asignado y equipo, que
pueden estar vacíos además, que se usan para la información que está sobre
la vista del registro (el div con la clase css: `d-flex flex-wrap
justify-content-end align-items-center gap-3 text-secondary mb-2 small`)."

Ese div es la franja fija de auditoría de `entity/detail.html.twig`
(`docs/40`) — hoy solo muestra "Usuario asignado"/"Equipos" cuando
`EntityMeta::$supportsOwnScope`/`$supportsTeamScope` son `true`
(`EntityDetailPageController::auditInfo()`/`teams()`). El pedido es que
esos dos flags dejen de ser una elección para toda entidad de negocio.

## Decisiones aprobadas antes de tocar código

Dos preguntas, las dos con la opción recomendada:

1. **Alcance**: aplica solo a entidades de negocio — `Account`, `Contact`,
   `Task`, y cualquier entidad creada desde el Entity Manager
   (`SchemaSynchronizer::createEntity()`). `User`, `Team` y `Role` quedan
   explícitamente afuera — siguen con `supportsOwnScope()`/
   `supportsTeamScope()` en `false`, sin la franja de auditoría, igual que
   siempre.
2. **Forzado**: en vez de dejar `ownScope`/`teamScope` opcionales pero
   marcados por defecto, se sacan del todo del formulario "Nueva entidad"
   — `createEntity()` ya no las acepta como parámetro, las fuerza siempre
   a `true` internamente. Ningún caller (formulario web, comando de
   consola, un futuro caller que nadie escribió todavía) puede crear una
   entidad de negocio sin la franja de auditoría.

## Qué faltaba exactamente

`Account`/`Contact` (`docs/46`) ya tenían `supports_own_scope = 1,
supports_team_scope = 1` sembrado en `database/schema.sql`. `Task`
(`TaskDefinition::supportsOwnScope()`/`supportsTeamScope()`) también ya
declaraba los dos en `true`. `EntityDetailPageController::auditInfo()`/
`teams()` ya leían esos flags genéricamente — no hacía falta tocar nada ahí,
confirmado releyendo ambos métodos: el único camino que todavía dejaba
crear una entidad de negocio con alguno de los dos en `false` era
`SchemaSynchronizer::createEntity()` — expuesto como dos checkboxes en
`/admin/schema/entities/new` y como `--own-scope`/`--team-scope` en
`xplaya:schema:create-entity`.

## Qué se hizo

- **`Admin/SchemaSynchronizer.php`**: `createEntity(string $name, string
  $tableName): void` — ya no recibe `supportsOwnScope`/`supportsTeamScope`,
  los fija a `true` como primera línea del método. El resto del método
  (DDL de `assigned_user_id`, `insertEntityDefinition()`, permisos por
  defecto, alta en el menú) queda igual — ya leía esas dos variables
  locales, no le importa de dónde salen.
- **`Http/Controller/SchemaCreateEntityPageController.php`**: el formulario
  ya no lee `ownScope`/`teamScope` de la request ni se los pasa a
  `createEntity()` — llama con nombre y tabla nada más.
- **`Resources/views/admin/schema/entity_new.html.twig`**: los dos
  checkboxes ("Alcance own", "Alcance team") se reemplazan por una línea
  informativa: toda entidad nueva ya incluye usuario asignado y equipos,
  sin nada que elegir.
- **`Command/CreateEntityCommand.php`**: `--own-scope`/`--team-scope` se
  sacan de `configure()` — mismo motivo, ya no hacen nada.
- **Tests** (`backend/tests/Integration/SchemaSynchronizerTest.php` y los
  fixtures de `MenuAdministrationTest.php`/`FieldEnumValueTest.php`/
  `FieldTypeChangeTest.php` que llamaban a `createEntity()` solo para tener
  una entidad de prueba): las ~70 llamadas que pasaban
  `supportsOwnScope`/`supportsTeamScope` explícito se actualizan a la nueva
  firma de dos argumentos. `test_creating_an_entity_produces_a_verified_ready_table`
  ahora también confirma `supports_team_scope = 1`.
  `test_an_entity_without_own_scope_gets_no_assigned_user_id_column` — que
  probaba justo el caso que ahora es imposible — se reemplaza por
  `test_creating_an_entity_always_forces_own_and_team_scope`, que confirma
  lo contrario: la columna `assigned_user_id` siempre existe y los dos
  flags de `EntityMeta` siempre dan `true` tras `createEntity()`.

## Qué queda fuera, a propósito

- **`User`/`Team`/`Role`** no se tocan — siguen sin franja de auditoría,
  ninguna de las tres pasa por `createEntity()`.
- **`enableCustomization()`** no se toca — ya leía `supportsOwnScope`/
  `supportsTeamScope` desde el `EntityMeta` real de la entidad de código
  que abre a personalización, nunca los recibía como parámetro elegible.
- **Ninguna migración automática contra tu base real.** `Account`,
  `Contact` y `Task` ya estaban en `true`/`true` desde antes de este
  cambio — no necesitan nada. Pero si alguna vez creaste OTRA entidad de
  negocio desde `/admin/schema/entities/new` con algún checkbox destildado
  antes de esta ronda, esa entidad quedó con `supports_own_scope = 0` y/o
  `supports_team_scope = 0` en tu base — este cambio no la corrige sola.
  Correlo para chequear:

  ```sql
  SELECT name, table_name, supports_own_scope, supports_team_scope
  FROM xplaya_entity_definition
  WHERE supports_own_scope = 0 OR supports_team_scope = 0;
  ```

  Si esa consulta no devuelve filas, no hace falta nada más. Si devuelve
  alguna, avisame el nombre de la entidad — el arreglo depende de si ya
  tiene o no la columna `assigned_user_id` (un `ALTER TABLE ... ADD COLUMN
  assigned_user_id VARCHAR(24) NULL` si falta, más un `UPDATE
  xplaya_entity_definition SET supports_own_scope = 1, supports_team_scope
  = 1 WHERE name = '...'` y un reinicio de caché de metadatos) y prefiero
  darte el SQL exacto para ese caso puntual en vez de uno genérico que
  podría no aplicar.

## Revisión: default `true` en vez de forzado sin excepción

Probada la primera versión (Decisión 2 de arriba: sacar `ownScope`/
`teamScope` del todo, sin excepción posible), Cristian pidió volver atrás
en un punto: sacarlas del formulario resultaba confuso apenas hiciera
falta una entidad auxiliar/técnica de verdad sin dueño ni equipo — mejor
que la opción exista pero nazca tildada, así el usuario que no piensa en
esto de entrada igual queda cubierto, y quien sí necesita el caso
particular puede destildar.

Cambio sobre lo de arriba (no reemplaza la Decisión 1 — el alcance sigue
acotado a entidades de negocio, `User`/`Team`/`Role` siguen afuera):

- **`Admin/SchemaSynchronizer.php`**: `createEntity()` recupera los dos
  parámetros, ahora con default `true` (`bool $supportsOwnScope = true,
  bool $supportsTeamScope = true`) en vez de sin parámetros y forzados.
  Quien no pasa nada obtiene el mismo resultado que la versión anterior;
  quien pasa `false` explícito abre la puerta de la entidad auxiliar.
- **`Http/Controller/SchemaCreateEntityPageController.php`** /
  **`entity_new.html.twig`**: los dos checkboxes vuelven al formulario,
  tildados por defecto en el GET inicial (`values.ownScope`/
  `values.teamScope` en `true`) — el mismo `$request->request->has(...)`
  de siempre en el POST alcanza: al nacer tildado, destildar es la única
  forma de que `has()` dé `false`.
- **`Command/CreateEntityCommand.php`**: `--own-scope`/`--team-scope`
  vuelven, ahora como `InputOption::VALUE_NEGATABLE` con default `true` —
  `--no-own-scope`/`--no-team-scope` es el opt-out desde consola.
- **Tests**: `test_creating_an_entity_always_forces_own_and_team_scope` se
  renombra a `test_creating_an_entity_defaults_to_own_and_team_scope`
  (mismo cuerpo, ya no dice "nunca se puede pasar `false`") y se agrega
  `test_creating_an_entity_can_opt_out_of_own_and_team_scope`, que prueba
  justo lo que la versión anterior había vuelto imposible: pasar
  `supportsOwnScope: false, supportsTeamScope: false` explícito sigue sin
  crear la columna `assigned_user_id` ni marcar los alcances.

## Dos bugs preexistentes, encontrados probando esto en vivo

Ninguno de los dos lo introdujo esta ronda — los dos eran gaps de docs/40
(la franja fija de auditoría) que nadie había tocado en la práctica hasta
que este cambio hizo que una entidad del Entity Manager tuviera
`supportsTeamScope=true` por primera vez.

**1. `EntityAssignController`/`EntityTeamsController` nunca se registraron
en `services.yaml`.** Este proyecto registra cada controlador a mano, sin
autodiscovery por carpeta — los dos endpoints POST de docs/40 quedaron
afuera del archivo desde que se escribieron, y fallaban con
`InvalidArgumentException: ... does not exist in the container` recién al
usarlos por primera vez. Arreglo: dos líneas nuevas en
`Resources/config/services.yaml`, mismo patrón que cualquier otro
controlador del archivo — no toca lógica.

**2. `DbEntityMetaProvider::toMeta()` nunca declaraba una relación
`teams`.** `EntityDetailPageController::teams()` resuelve "Equipos" vía
`DataAccess::relate($type, $id, 'teams', ...)`, que necesita una
`RelationDefinition` llamada `teams` en el `EntityMeta` de la entidad —
`TaskDefinition` la declara a mano (`RelationType::ManyToMany` hacia
`'Team'`, `viaTable: 'entity_team'`), pero `DbEntityMetaProvider` (el lado
del Entity Manager) siempre devolvía `[]` de relaciones propias. El
resultado: la escritura funcionaba (`EntityTeamsController` llama a
`DataAccess::replaceTeams()`, directo sobre `entity_team`, sin pasar por
esta resolución), pero la lectura tiraba `InvalidArgumentException`
(capturada en `teams()`, silenciosa) y "Equipos" se mostraba siempre vacío
en la franja, sin importar lo que hubiera en la base. Invisible hasta
ahora porque ninguna entidad del Entity Manager tenía `supportsTeamScope`
en `true` antes de este ítem. Arreglo: `toMeta()` ahora agrega esa misma
`RelationDefinition('teams', RelationType::ManyToMany, 'Team', viaTable:
'entity_team')` — sin `isManaged` (default `false`), igual que
`Task.teams`, para que seguridad quede exactamente igual (`relate()` no es
un método nuevo ni distinto) y para que `relatedSections()` NO la sume
también al panel genérico de "registros relacionados" de B004 — dos
paneles distintos escribiendo la misma tabla hubiera sido el problema que
`RelationDefinition::$isManaged` existe justamente para evitar. Tests
nuevos en `DbEntityMetaProviderTest`: la relación aparece con
`supportsTeamScope=true`, no aparece con `false`.

## Corrección al punto 2: viaTable físico, no lógico

El arreglo de arriba (agregar la RelationDefinition('teams', ...,
viaTable: 'entity_team')) tenía un bug propio — no de docs/40, de esta
misma corrección. Cristian probó en vivo: el team se actualizaba bien en
la base pero no se reflejaba en la vista, y después, al recargar el
detalle de una entidad llamada "Esta sí" (con espacio y tilde), la página
explotaba con SyntaxErrorException ("... near 'sí_id = ...'").

Motivo: `viaTable: 'entity_team'` usaba el nombre lógico de la tabla, no
el físico (`xplaya_entity_team`, con el prefijo de `TableNaming`) —
exactamente lo que `EntityDefinition::toMeta()` sí hace para una relación
de código como `Task.teams`, vía `$naming->physical($r->viaTable)`. Con
el lógico sin convertir, `DataAccess::relateViaJunction()` compara
`$junctionTable` (ya físico, viene de `RelationDefinition::$viaTable` tal
cual) contra `$this->naming->physical('entity_team')` para decidir si la
tabla puente es la genérica y polimórfica (`entity_team`, columnas fijas
`entity_type`/`entity_id`/`team_id`) o una dedicada de B004 (columnas
derivadas del nombre de cada entidad vía `JunctionNaming::columnFor()`).
Sin physicalizar, esa comparación daba `false` y la resolución caía por
el camino de tabla dedicada — derivando una columna a partir de "Esta sí"
tal cual, espacio y tilde incluidos, lo que produce un identificador SQL
inválido apenas se concatena crudo en la consulta. Para un nombre normal
sin espacios (por ejemplo "Vendor") el síntoma hubiera sido más discreto
— una columna `vendor_id` inexistente en `entity_team` — pero la
resolución ya estaba mal en los dos casos, solo que uno rompe más
ruidosamente que el otro.

Arreglo: `viaTable: $this->naming->physical('entity_team')` en vez de
`viaTable: 'entity_team'` — el mismo patrón que `EntityDefinition::
toMeta()` ya usaba. `JunctionNaming::columnFor()` sigue sin sanitizar
nombres con espacios/tildes/puntuación para el caso de una relación
dedicada de verdad (B004), pero eso queda fuera de este ítem:
`SchemaGateway::createJunctionTable()` valida el identificador antes de
crear la tabla dedicada (assertIdentifier()), así que ninguna relación
dedicada con un nombre roto llega a existir — no era el camino que
produjo este crash, y no hay una entidad real hoy que lo dispare.

Aprovechando que tocaba este mismo test, se corrigió también un bug
preexistente y sin relación con esto: cada test de
`DbEntityMetaProviderTest` instanciaba `DbEntityMetaProvider` con un solo
argumento, pero el constructor real pide un segundo argumento obligatorio
(`FieldEnumValueGatewayInterface`, sin default) desde el trabajo de
enum-catalog — nunca se había notado porque `phpunit` no corre en este
entorno. Se agregó un `fakeEnumGateway()` mínimo y se corrigieron las
diez instanciaciones del archivo (una de ellas también tenía un
`TableNaming` en la posición equivocada del constructor).

## Qué falta para probarlo

`php -l` en los archivos PHP tocados, barrido de `docs/NN` fuera de `.md`,
balance de tags de `entity_new.html.twig` — corridos y limpios. Tests
actualizados en `SchemaSynchronizerTest`/`MenuAdministrationTest`/
`FieldEnumValueTest`/`FieldTypeChangeTest` como se detalla arriba. No se
corrió `phpunit` real (sin `vendor/` instalado en este entorno) — antes de
dar el ítem por probado hace falta, contra una base real:

- Correr la consulta de arriba contra `xplaya_entity_definition` y avisar
  si devuelve algo.
- Crear una entidad nueva desde `/admin/schema/entities/new` sin tocar los
  checkboxes (nacen tildados) y confirmar que el detalle de un registro de
  esa entidad muestra "Usuario asignado" y "Equipos" en la franja fija
  (vacíos está bien, es lo esperado para un registro recién creado sin
  asignar). Después, crear otra destildando los dos y confirmar que esa
  sí queda sin la franja — el opt-out real para una entidad auxiliar.
- Confirmar que `User`/`Team`/`Role` siguen exactamente igual — sin franja
  de auditoría en su detalle.
- Reasignar "Usuario asignado" y cambiar "Equipos" desde la franja fija de
  un registro de una entidad del Entity Manager, y confirmar que el
  cambio se refleja al instante en la vista, no solo en la base.
- Recargar el detalle de un registro de la entidad "Esta sí" (u otra con
  espacio/tilde en el nombre) y confirmar que ya no tira
  `SyntaxErrorException` — y que "Equipos" ahora sí se ve en la franja.
- `phpunit`/`deptrac` completos.
