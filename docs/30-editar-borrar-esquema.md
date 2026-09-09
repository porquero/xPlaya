# 30 — Editar y borrar una entidad, campo o relación ya creados

Pedido de Cristian (B006 del backlog de `ESTADO.md`): el Entity Manager
(docs/17, docs/20) hasta esta ronda solo sabía crear — entidad, campo,
relación — nunca editar ni borrar nada ya creado. Antes de escribir una
línea se le presentaron cuatro decisiones de alcance, las cuatro
resueltas por Cristian:

## 0. Las cuatro decisiones, antes de tocar código

1. **Hasta dónde llega "editar un campo"**: solo lo que CLAUDE.md regla 11
   permite. Esa regla congela para siempre el nombre lógico y el tipo de
   un campo — "ni para el administrador ni para nadie" — porque renombrar
   corrompería en silencio `role_permission_field.field` y las claves de
   i18n, y cambiar el tipo ya tiene su propio camino (*expand and
   contract*, docs/10 §8). Lo que queda, y es exactamente lo que este
   capítulo edita: valor por defecto, el flag "dato personal", y relajar
   NOT NULL a anulable — nunca al revés.
2. **Qué pasa si algo todavía depende de lo que se borra** (una relación
   activa apuntando a la entidad o al campo que se quiere borrar):
   comportamiento avanzado, sin bloqueo y sin cascada. Se marca lo pedido
   como borrado y listo — nada más se toca. Un registro de otra entidad
   que lo referenciaba pasa a mostrar el id crudo en vez del valor
   resuelto, y clickear ese id da 404.
3. **El campo FK que una relación provisionó, al borrar la relación**:
   queda como un campo normal de tipo `Id` — no se borra ni se deprecia
   junto con la relación.
4. **Reactivar algo borrado**: fuera de esta ronda, mismo criterio que
   otros "Lo que falta" de docs/17 y docs/20 — `deleted = 1` es
   reversible en la base (no es un DROP), pero sin botón todavía.

## 1. Por qué no hizo falta ninguna migración

Las tres tablas del catálogo de esquema (`xplaya_entity_definition`,
`xplaya_field_definition`, `xplaya_relation_definition`) ya tenían su
columna `deleted` desde que se crearon — CLAUDE.md regla 9 ("borrado
lógico: `deleted = 1`, nunca `DELETE`") se aplicó a estas tablas desde el
día uno, aunque nada la usara todavía. Y las tres consultas de lectura de
`SchemaGateway`/`RelationGateway` ya filtraban `deleted = 0` desde antes
de esta ronda — un comentario de `CompositeEntityMetaProvider::all()`
literalmente decía "hoy no hay forma de borrar una entidad ... pero nunca
está de más no asumirlo acá". Este capítulo es, en ese sentido, la otra
mitad de un diseño que ya estaba puesto: agregar los métodos que
escriben `deleted = 1`, nunca una columna nueva.

Lo mismo para "editar un campo": `default_value`, `is_personal_data` y
`nullable` ya eran columnas de `xplaya_field_definition` desde
`addField()` (docs/10 §7) — este capítulo solo agrega la forma de
volver a escribirlas.

## 2. `SchemaSynchronizer`: cuatro operaciones nuevas

- **`deleteEntity(name)`** — rechaza de entrada cualquier nombre que
  `EntityRegistry` reconozca (Account, Contact, Task, User, Team, Role, o
  lo que un bundle cliente tague): existen en código, "borrarlas" de la
  base no las haría desaparecer y dejaría `setCustomizable()`/`addField()`
  en un estado inconsistente. Solo una entidad creada de una con
  `createEntity()` puede pasar por acá. `isCodeDefined()` es el método
  nuevo que se lo pregunta a `EntityRegistry` directamente — inyectado en
  `SchemaSynchronizer` igual que ya lo inyecta `CompositeEntityMetaProvider`
  para la misma distinción (`Admin: [Access, Schema]` en `deptrac.yaml` ya
  permitía este acoplamiento, no hizo falta tocar esa regla).
- **`deleteField(entity, logicalName)`** — sin ninguna restricción
  especial para la columna FK de una relación activa (decisión §0.2). Si
  el campo no tiene fila en `field_definition` (un campo de sistema, o
  hardcodeado en una `*Definition` de código), lo rechaza con el mismo
  mensaje que ya usa `changeFieldType()` para un campo inexistente.
- **`deleteRelation(entityA, entityB)`** — igual que `existsBetween()`,
  acepta el par en cualquier orden: no importa si el borrado se pidió
  desde la página del lado "muchos" o del lado "uno". Nunca toca el campo
  FK (decisión §0.3) — `RelationGatewayInterface::findBetween()` es el
  método nuevo que ubica la fila a marcar borrada.
- **`editField(entity, logicalName, newDefaultValue, isPersonalData, relaxToNullable)`**
  — `$relaxToNullable` es unidireccional al punto de que el método ni
  siquiera tiene un parámetro que pida el sentido contrario: no existe
  forma de pedirle "volvé a NOT NULL" a esta función. Un campo ya anulable
  ignora el flag en silencio (objetivo ya cumplido, no es un error) — el
  formulario ni le muestra el checkbox. Reusa las mismas dos validaciones
  de `addField()` (docs/10 §2): "Texto largo" nunca admite un default no
  nulo, y NOT NULL siempre necesita uno explícito. `SchemaGateway::modifyColumn()`
  (el `ALTER TABLE ... MODIFY COLUMN` que esto necesita) solo se ejecuta
  cuando el valor por defecto o la nulabilidad realmente cambian — a
  diferencia de `addColumn()`, `MODIFY COLUMN` no tiene garantía de
  `ALGORITHM=INSTANT`, así que un campo editado solo en `isPersonalData`
  nunca toca la tabla física.
- Un campo `deprecated` (docs/10 §8) rechaza `editField()` — ya dejó de
  servirse por el motor, no tiene sentido seguir ajustándole el default o
  el flag de dato personal.

## 3. La UI: qué se ve y qué no

En `/admin/schema/entities/{entity}`:

- Botón **"Borrar entidad"** en las acciones de la página, solo si
  `deletable` (managed **y** no de código) — para una de EntityRegistry
  simplemente no aparece, en vez de mostrar un botón que siempre va a
  fallar.
- Columna de acciones en la tabla de **Relaciones**: un "Borrar" por fila,
  con confirmación explicando que el campo FK no se borra.
- Columna de acciones en la tabla de **Campos**: "Editar"/"Borrar" solo
  para los campos que tienen fila en `field_definition`
  (`SchemaSynchronizer::managedFieldNames()`, el método nuevo que se lo
  pregunta a la base en vez de inferirlo de `FieldVisibility` — un campo
  `Standard` puede venir de código igual que de `field_definition`, así
  que la visibilidad sola no alcanza para saber si es editable). "Editar"
  además desaparece para un campo `deprecated` — solo queda "Borrar".
- **`/admin/schema/entities/{entity}/fields/{field}/edit`** (pantalla
  nueva): nombre lógico, columna y tipo se muestran de solo lectura,
  nunca en un `<input>` — regla 11 en la propia UI, no solo en el
  backend. El checkbox "Permitir valores nulos" ni siquiera se renderiza
  si el campo ya es anulable.

## 4. Degradado gracioso: sin cascada, sin romper nada

La decisión §0.2 ("sin bloqueo, sin cascada") solo funciona sin abrir un
agujero si todo lo que ya lee una relación tolera que el otro lado haya
desaparecido. Se auditaron los tres lugares que lo hacen:

- **`EntityCreatePageController`/`EntityEditPageController::relationLabels()`**
  — ya envolvía la resolución del label en `catch (AccessException)` con
  el comentario explícito "muestra el id crudo en vez de un label
  resuelto". No hizo falta tocar una línea: `UnknownEntityException`
  (la que tira `EntityMetaProviderInterface::get()` sobre una entidad
  borrada) ya es subclase de `AccessException` — el mismo catch que
  cubría "sin permiso de lectura" ya cubría "la entidad ya no existe".
- **`EntityDetailPageController::relatedSections()`** — mismo catch,
  mismo motivo, para el panel de registros relacionados (docs/21) cuando
  el lado destino de un `HasMany` fue borrado. Sí hizo falta un agregado:
  cuando lo que se borra es el CAMPO FK de una relación activa (decisión
  §0.2 sobre campos, no sobre entidades), `EntityMeta::columnFor()` tira
  `\InvalidArgumentException` — una excepción que no es subclase de
  `AccessException` y que antes de esta ronda tumbaba toda la página. Se
  agregó un segundo `catch` que la atrapa igual, con el mismo criterio de
  "omitir la sección, no romper la página" que docs/21 §5 ya documentaba
  para "sin acceso de lectura al destino".
- **`EntityPickerSearchController`** — ya tiraba 404 sobre una entidad
  inexistente antes de esta ronda (la misma ruta que un campo `type` mal
  escrito produciría siempre) - no necesitó cambios.

## 5. Qué NO cambió

- Ningún nombre de columna, tabla ni base de datos — cero migraciones
  manuales para esta ronda (ver §1).
- `role_permission`/`role_permission_field` de una entidad o campo
  borrado: no se tocan. Quedan como filas huérfanas, inofensivas —
  ScopeResolver/FieldSecurity nunca las consultan para algo que
  `EntityMetaProviderInterface` ya no reporta como existente.
- El ítem de menú que `MenuGatewayInterface::appendEntityItem()` agregó al
  crear la entidad (docs/28): sigue ahí después de borrarla. Clickearlo
  lleva a `/entities/{nombre}`, que ahora da 404 — un administrador puede
  esconderlo a mano desde `/admin/menu` si le molesta, pero esta ronda no
  lo automatiza (no era parte de las cuatro decisiones de §0).
- `DataAccess::relate()`/`related()` (docs/19) sobre una relación cuyo
  campo FK fue borrado directamente: sigue funcionando mal si se llega a
  llamar en un contexto que no sea `relatedSections()` (docs/20 §5 ya
  advertía que `related()` casi no tiene rutas reales que lo llamen) —
  fuera de alcance arreglarlo de raíz para esta ronda.

## 6. Verificación sugerida

1. `phpunit --filter SchemaSynchronizerTest` — 13 tests nuevos: borrar
   entidad (oculta pero conserva tabla y datos), rechazo sobre una
   entidad de código, borrar campo (ídem, conserva columna y datos),
   borrar el campo FK de una relación activa sin tocar la relación,
   borrar una relación sin tocar su campo FK, y editar campo (default,
   dato personal, relajar NOT NULL en un solo sentido, rechazo sobre
   "Texto largo" con default, rechazo sobre un campo deprecated).
2. `deptrac analyse --config-file=deptrac.yaml` — sin reglas nuevas
   (Admin ya podía depender de Schema), solo para confirmar que
   `EntityRegistry` inyectado en `SchemaSynchronizer` no rompe nada.
3. En el navegador: crear una entidad de prueba con un campo y una
   relación hacia otra entidad. Borrar el campo FK de la relación sin
   borrar la relación — confirmar que la entidad "uno" sigue mostrando su
   panel de relacionados sin romperse (puede quedar vacío, no debe dar
   error 500). Borrar la relación — confirmar que el campo FK sigue
   apareciendo como campo normal. Borrar la entidad — confirmar que
   vuelve al listado con un mensaje de éxito, y que entrar a su URL vieja
   da 404.
4. Editar un campo NOT NULL: cambiarle el valor por defecto, después
   marcar "Permitir valores nulos" y guardar — confirmar que el checkbox
   desaparece la próxima vez que se entra a editarlo.
