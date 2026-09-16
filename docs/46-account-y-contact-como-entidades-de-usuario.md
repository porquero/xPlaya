# 46 — Account y Contact como entidades de usuario

## Pedido

"Las entidades Account y Contact quedaron como en el limbo, no son de
sistema y tampoco se pueden personalizar como una de usuario. Pásalas a
usuario como también sus campos que no son de sistema, como: firstName,
lastName, email, phone, title, industry, website, creditLimit."

El "limbo" era real y verificable: desde que existe
`SchemaSynchronizer::isCodeDefined()` (y las pestañas "Usuario"/"Sistema"
de `/admin/schema/entities`, agregadas en esta misma ronda, sin número de
docs propio), Account y Contact aparecían en "Sistema" porque
`EntityRegistry` las conocía — pero a diferencia de Task/User/Team/Role,
nunca se les había corrido `enableCustomization()`: tenían cero fila en
`xplaya_entity_definition`. Eso significa que `addField()`, `deleteField()`
y `deleteEntity()` las rechazaban con "No entity named ... exists" — ni
"Sistema" administrable (como sí lo sería una entidad de código abierta a
personalización) ni "Usuario" de raíz.

## Por qué esta arquitectura

**Convertir de raíz, no solo "abrir a personalización".** `enableCustomization()`
ya existía para dejar agregar campos NUEVOS a una entidad de código, pero
nunca cambia lo que `isCodeDefined()` responde: la clase `*Definition` sigue
registrada, sigue siendo "Sistema", y sus campos hardcodeados (`firstName`,
`industry`, etc.) siguen sin una fila en `field_definition` — invisibles
para `editField()`/`deleteField()`. Eso no es lo que se pidió: el pedido es
que Account/Contact se vuelvan indistinguibles de una entidad creada desde
cero con el Entity Manager, con sus campos de negocio editables/borrables
uno por uno. Eso exige borrar `AccountDefinition`/`ContactDefinition` de
`services.yaml` (para que `isCodeDefined()` pase a `false`) y darle a cada
campo de negocio una fila real en `field_definition`.

**Nunca corre DDL, porque nunca hace falta.** La tabla y las columnas de
Account/Contact existen desde el día uno (`database/schema.sql`, sección
5, sin cambios en esta ronda) — la única razón por la que este ítem es
"convertir metadata", no "migrar datos". Ningún `ALTER TABLE` en este
ítem: cada fila nueva de `field_definition` describe una columna física que
ya está ahí, con el mismo `nullable`/`is_personal_data` que la clase
`*Definition` ya declaraba (verificado columna por columna contra
`database/schema.sql`, no de memoria).

**Las filas van directo en `database/schema.sql`, no vía consola o una
migración corrida a mano en producción.** Cada entidad/campo/relación que
un administrador crea a partir de ahora seguirá pasando por
`SchemaSynchronizer` (`createEntity()`/`addField()`/`createRelation()`) — es
"el único camino autorizado", como dice su propio docblock. Pero
Account/Contact no son una decisión que un administrador tome en runtime:
son parte del instalable fijo, exactamente igual que las seis entidades de
`xplaya_entity_type` (sección 1) o las filas de `role_permission`/
`menu_item` que estas dos entidades ya tenían seedeadas en
`database/schema.sql`/`seed_demo.sql` desde mucho antes de esta ronda —
metadata de catálogo para un install nuevo, no una operación administrativa
repetible. Escribirlas directo en `schema.sql` evita además una ventana de
downtime real: si el borrado de `services.yaml` se desplegara ANTES de que
existiera la fila de `entity_definition`, Account/Contact desaparecerían
por completo (ni código, ni base) hasta que alguien corriera un comando —
con las dos cosas en el mismo archivo, el mismo `git deploy` deja todo
consistente de una.

**`name` y `description` entran también, aunque Cristian no los pidió
explícitamente.** Son los otros dos campos de negocio que `AccountDefinition`
ya declaraba (`industry`/`website`/`creditLimit` sí estaban en su lista;
`name`/`description` no). Dejarlos afuera de `field_definition` los habría
dejado huérfanos: seguirían funcionando (la columna física sigue estando,
`DataAccess`/`RowMapper` no dependen de esta tabla para nada salvo
listar campos administrables) pero invisibles para `editField()`/
`deleteField()` — exactamente el mismo "limbo" que este ítem existe para
resolver, solo que a nivel de un campo en particular en vez de la entidad
entera. Se lo planteé a Cristian antes de tocar código y confirmó migrarlos
también.

**La relación `Contact.account` se reconstruye, no se pierde.**
`ContactDefinition` ya declaraba `RelationDefinition('account', BelongsTo,
'Account')` sobre la columna `account_id` — borrar la clase sin más habría
tirado esa relación entera. Se reconstruyó con una fila nueva en
`xplaya_relation_definition` (`many_entity: 'Contact'`, `one_entity:
'Account'`, `belongs_to_name: 'account'`, `has_many_name: 'contacts'`,
`fk_column: 'account_id'`) — la misma columna física de siempre, ninguna
columna nueva. `CompositeEntityMetaProvider::all()` ya sabía fusionar esto
desde docs/20 (relaciones administradas): agrega un `BelongsTo` a Contact y
un `HasMany` (sin junction) a Account, sin importar si esas dos entidades
son de código o de base — el motor nunca distingue el origen.

Un efecto secundario bueno de esto: `Account.contacts` (`HasMany`, sin
junction) activa por primera vez, en un dato real, un camino que el motor
ya tenía construido pero nunca ejercitado —
`DataAccess::relateViaForeignKey()` (docs/20/21) — porque hasta ahora
ninguna relación administrada de ese tipo (siempre "muchos a uno" recién
creada por un administrador) tenía datos reales de fixture/producción
cargados de antes. `EntityDetailPageController::relatedSections()` ya sabe
mostrar un panel de "registros relacionados" para cualquier `HasMany` sin
junction — Account gana ese panel para sus contactos, algo que la vieja
relación `ManyToMany` (`account_contact`) nunca tuvo (esa clase de relación
está deliberadamente fuera de `relatedSections()` todavía, ver docs/20 §5).

**Qué se pierde, y por qué se aceptó.** Cristian vio el trade-off completo
antes de aprobar nada:

- `Account.contacts`/`Contact.accounts` (Muchos a Muchos vía la tabla
  puente `account_contact`, historial de "qué contactos pasaron por esta
  cuenta y con qué rol"). No existe hoy una forma administrada de declarar
  una relación Muchos a Muchos (docs/20 §5) — reconstruirla habría exigido
  construir esa capacidad completa, fuera de alcance de este pedido. La
  tabla `account_contact` y sus filas NO se tocan (regla 9, nunca DROP) —
  solo dejan de estar declaradas para el motor, exactamente igual que borrar
  una relación con `deleteRelation()` deja el campo FK intacto.
- `Account.tasks`/`Contact.tasks` (relación polimórfica, `parent_type`/
  `parent_id` en `xplaya_task`). Tampoco existe una forma administrada de
  declarar esa forma — `createRelation()` solo produce
  `BelongsTo`/`HasMany` simple.
- La franja "Equipos" del detalle, solo para estas dos entidades. Esto es
  puramente cosmético, no de seguridad: `ScopeResolver` exige el alcance
  'team' leyendo `entity_team` por `$meta->supportsTeamScope` (que sigue en
  `true` para Account y Contact, sin cambios), y asignar equipos al
  crear/editar un registro (`DataAccess::resolveTeams()`/`replaceTeams()`)
  usa ese mismo chequeo — nunca la relación `RelationDefinition` llamada
  "teams". `EntityDetailPageController::teams()` simplemente no encuentra
  esa relación, cae en su propio `catch (AccessException|\InvalidArgumentException)`,
  y omite la franja — el mismo camino que ya usan `User`/`Team`, que nunca
  tuvieron alcance de equipo en absoluto.

## Qué se hizo

- **`packages/xplaya-core/src/Schema/Definition/AccountDefinition.php`** y
  **`ContactDefinition.php`**: borrados.
- **`packages/xplaya-core/src/Resources/config/services.yaml`**: se
  sacaron sus dos registros del `tagged_iterator xplaya.entity` — comentario
  nuevo explicando por qué y a dónde se mudó esa información.
- **`database/schema.sql`**, sección 5c (nueva, después del `CREATE TABLE
  xplaya_relation_definition`): `INSERT` directo en
  `xplaya_entity_definition` (2 filas), `xplaya_field_definition` (11 filas
  - 5 de Account incluyendo `name`/`description`, 5 de Contact, más
  `accountId`), y `xplaya_relation_definition` (1 fila, `Contact.account`/
  `Account.contacts`). Ningún `ALTER TABLE` — las columnas físicas ya
  existían desde la sección 5 del mismo archivo.
- **`packages/xplaya-core/src/Http/Controller/EntityDetailPageController.php`**:
  docblock de `teams()` actualizado explicando el nuevo motivo por el que
  Account/Contact llegan a `null` (ya no "no participa de entity_team",
  sino "participa, pero ya no declara la relación").
- **`packages/xplaya-core/src/Schema/DbEntityMetaProvider.php`**: docblock
  actualizado (la referencia a `AccountDefinition` como "forma de
  referencia" pasa a `TaskDefinition`, la única entidad de código que sigue
  teniendo esa forma).
- **Tests**:
  - `backend/tests/Unit/Schema/EntityRegistryTest.php` y
    `CompositeEntityMetaProviderTest.php`: usaban `AccountDefinition`/
    `ContactDefinition` como el ejemplo genérico de "una entidad de código
    cualquiera" (nada específico de Account) — retargeteados a
    `TaskDefinition`, que sigue existiendo.
  - `backend/tests/Integration/SchemaSynchronizerTest.php`:
    `test_deleting_a_code_defined_entity_is_rejected()` retargeteado de
    `'Account'` a `'Task'` (Account ya no es código, así que
    `deleteEntity('Account')` dejó de ser el caso que ese test cubre — hoy
    es una operación legítima). Se agregaron dos tests nuevos:
    `test_account_is_no_longer_code_defined_but_is_now_a_managed_user_entity()`
    (confirma `isCodeDefined()`/`isManaged()`/`isCustomizable()`, y que
    `addField()` ya funciona sobre Account) y
    `test_contact_account_relation_survives_the_conversion_to_user_entities()`
    (confirma la relación reconstruida en las dos direcciones).
  - `backend/tests/Integration/DataAccessTest.php`: los tres tests que
    llamaban `relate('Account', ..., 'contacts'|'tasks'|'teams', ...)` se
    ajustaron: el de `contacts` vía la vieja tabla puente pasa a probar la
    misma relación ya reconstruida vía FK (mismos datos de fixture, mismo
    resultado esperado); el de `teams` se retargeteó a `'Task'` (relación
    que no se tocó); el de `tasks` (`relateViaParentColumns`,
    PolymorphicChildren) se borró — ninguna otra entidad del fixture
    ejercita esa relación, ver "Qué queda fuera" más abajo.

## Qué queda fuera, a propósito

- Sin forma administrada de declarar Muchos a Muchos ni relaciones
  polimórficas (docs/20 §5) — por eso las dos relaciones de Account/Contact
  que usaban esas formas se pierden en vez de reconstruirse.
- Sin cobertura de test para `DataAccess::relateViaParentColumns()`
  (PolymorphicChildren) después de esta ronda: Account y Contact eran las
  únicas dos entidades del fixture que la ejercitaban, y ninguna otra
  entidad de código declara hoy una relación de ese tipo. El código en sí
  no se tocó.
- `xplaya_account_contact` (la tabla puente) no se borra ni se vacía —
  queda con sus datos intactos, simplemente inerte para el motor (regla 9,
  igual que cualquier otro borrado lógico de relación).
- `xplaya_entity_type.is_custom` sigue en `0` para Account/Contact (no se
  tocó): esa columna es puramente descriptiva ("fijo en código" vs "creado
  por el Entity Manager"), nunca se lee de vuelta en ningún lado del motor,
  así que cambiarla no habría tenido ningún efecto funcional.
- `AccountDefinition.php`/`ContactDefinition.php` se borraron en vez de
  dejarse como código muerto — nada las sigue importando después de sacarlas
  de `services.yaml`.

## Qué falta para probarlo

`php -l` en los archivos PHP tocados, barrido de `docs/NN` fuera de `.md`
— corridos y limpios. Tests actualizados/nuevos como se detalla arriba. No
se corrió `phpunit` real contra una base de verdad (sin `vendor/`
instalado en este entorno) — antes de dar el ítem por probado hace falta,
contra una base real con `database/schema.sql`/`seed_demo.sql` aplicados
de cero:

- Entrar a `/admin/schema/entities` y confirmar que Account y Contact
  aparecen en la pestaña "Usuario", no en "Sistema".
- Entrar al detalle de esquema de Account/Contact y confirmar que sus
  campos de negocio (incluidos `name`/`description` en Account) se pueden
  editar y borrar como los de cualquier entidad creada desde cero.
- Agregarle un campo nuevo a Account desde `/admin/schema` y confirmar que
  funciona (antes de este cambio, hubiera rechazado con "No entity named
  Account exists").
- Abrir el detalle de una cuenta con contactos y confirmar que aparece un
  panel de "registros relacionados" listando sus contactos (esto es nuevo:
  antes esa relación no tenía panel).
- Abrir el detalle de un contacto y confirmar que su cuenta se sigue
  resolviendo/mostrando igual que antes (relación `BelongsTo`).
- Confirmar que la franja "Equipos" YA NO aparece en el detalle de
  Account/Contact, pero que asignar equipos al crear/editar un registro de
  cualquiera de las dos entidades sigue funcionando igual (el alcance
  'team' sigue exigido).
- Confirmar que "Borrar entidad" ahora está disponible para Account/Contact
  desde `/admin/schema` (antes, al ser de código, `deleteEntity()` la
  rechazaba siempre) — sin llegar a usarlo sobre datos reales, claro.
