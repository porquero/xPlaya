# 94 — Historial de actividad de un registro

Estado: **fases 1, 2 y 3 implementadas** (tabla, registro de creado/actualizado/borrado,
interruptor por entidad, columna a la derecha, comentarios de usuario,
anonimización y comentarios de reglas automáticas); fase 4 pendiente.

Un registro muestra su historial: cuándo se creó, cuándo se modificó, qué
comentó una persona y qué comentó una automatización. El vínculo con el
registro es polimórfico (`parent_type`/`parent_id`), igual que el de Task.

## Decisiones (Cristian)

1. Se registra también el **borrado**.
2. **Interruptor por entidad**, activado por defecto. Se apaga para `Label`,   `Parameter` y `Moneda` al sembrarlas.
3. Al anonimizar un registro (privacidad, Ley 21.719) el texto de sus
   comentarios se **reemplaza por letras X**.
4. Comentar exige **poder leer** el registro; no pide editarlo ni un permiso
   propio.
5. En la pantalla, el historial va **a la derecha del detalle, como columna**.

## Diseño

### Tabla de sistema, no entidad

`xplaya_record_activity` (nombre vía `TableNaming::physical('record_activity')`)
es insert-only, como `xplaya_data_privacy_log`. No aparece en el Entity Manager.
El permiso correcto es "ves el historial de un registro si puedes leer ese
registro", y `ScopeResolver` no sabe heredar permisos del padre. Contrapunto:
como entidad se ganaría CRUD y layouts, que aquí no hacen falta.

| Columna | Uso |
|---|---|
| `id` | VARCHAR(24) |
| `parent_type`, `parent_id` | vínculo polimórfico |
| `kind` | `created`, `updated`, `deleted`, `comment`, `automation_comment` |
| `actor_user_id` | persona, credencial de servicio o `user-system` |
| `rule_id` | nulo salvo que venga de una regla automática |
| `body` | TEXT, solo comentarios |
| `changed_fields` | JSON, solo `updated` |
| `created_at`, `deleted` | `deleted` = borrado lógico (regla 9) |

Índice `(parent_type, parent_id, deleted, created_at)`. Sin llaves foráneas
(regla 8).

### Se guarda estructura, no texto

Las frases ("[actor] ha creado [Entidad]:[registro]", "[actor] ha comentado: …")
se arman al mostrar, con las etiquetas administrables. Así respetan el idioma y
el nombre del actor siempre está al día.

### Cambios: solo nombres de campo

`changed_fields` guarda los nombres de los campos, nunca los valores, para no
filtrar datos que otro rol no ve ni datos personales. Al leer se filtra por los
campos legibles del lector (`FieldSecurity::readableFields()`); si no puede leer
ninguno de los cambiados, la entrada no se muestra. Mostrar "de X a Y" queda
para una fase posterior, con enmascarado por fila.

### Cómo quedó la fase 1

- `Access/ActivityLog.php` escribe por el mismo gateway que `DataAccess`
  (`EntityGatewayInterface::insert`), así la entrada vive o muere con la
  transacción del guardado. La lectura va por `PdoActivityGateway`.
- `DataAccess::create/update/delete` llaman al recorder dentro de su
  transacción; `delete()` pasa a ser siempre transaccional.
- El interruptor es `EntityMeta::$recordsHistory` (columna
  `records_history`, activo por defecto). Una entidad de código lo decide con
  `EntityDefinition::recordsHistory()` (Label lo apaga); una del Entity Manager,
  con `SchemaSynchronizer::setRecordsHistory()`. Moneda y Parameter vienen
  apagadas desde la siembra.
- Al mostrar, de un cambio solo se ven los campos que el lector puede leer
  (la fila que devuelve `find()` ya llega sin los demás).
- Sin pantalla todavía para el interruptor ni operación de Setup IA.
- El detalle muestra "Ver más" con `?activity=N` (20 por página, máximo 200).

### Cómo quedó la fase 2

- `ActivityLog::recordComment()` valida (texto no vacío, hasta 2000 caracteres,
  entidad con historial activo) y escribe una entrada `comment` por el gateway
  de `DataAccess`. `EntityCommentController` (POST
  `/entities/{type}/{id}/comments`) exige poder leer el registro con
  `DataAccess::find()`; un registro fuera de alcance responde 404.
- Solo el autor borra su comentario (`EntityCommentDeleteController`, borrado
  lógico). Un 'creado' o un comentario de automatización no se puede borrar así.
- `DataPrivacy::anonymizePersonalData()` reemplaza el texto de todos los
  comentarios del registro, de personas y de automatizaciones, por letras X
  (una por carácter) con `PdoActivityGateway::blankComments()`.
- Un administrador no puede borrar el comentario de otra persona: se deja para
  quien lo pida.

### Cómo quedó la fase 3

- Acción de reglas `addComment`: `{"type": "addComment", "text": "..."}` o con
  `"formula"` (exactamente una de las dos), más `relation`/`entity` y
  `ifMissing` como en `updateRecord`. Sin `relation` comenta el registro de
  la regla; con ella, los de la relación (incluido el origen de un `linkParent`).
- `ActivityLog::recordAutomationComment()` escribe una entrada
  `automation_comment` con el actor Sistema. Un texto vacío (una fórmula puede
  darlo a propósito) no escribe nada, y una entidad que apagó su historial
  después de definirse la regla se omite sin error; más de 2000 caracteres
  falla la regla.
- El validador rechaza al guardar la regla un destino sin historial y una
  fórmula inválida.
- `ActiveRule` (uno por request) lo fija `AutomationEngine` mientras corren las
  acciones de una regla y restaura el anterior al salir (las reglas se
  anidan). `ActivityLog` lo lee: todo lo que una regla escribe en el historial
  —comentarios y también los creado/actualizado/borrado que provoca— lleva su
  `rule_id`. Lo que hizo la persona que disparó la regla no lo lleva.
- La columna derecha muestra "por la regla «nombre»" bajo el actor (si la regla
  ya no existe, no muestra nada). El texto de ayuda del formulario de reglas,
  el contexto de Setup IA (`prompt-contexto.md` y su copia en `docs/`) y el
  ejemplo `database/pruebas/aprobacion-cambio-de-cliente.sql` incluyen la
  acción. No hay cambio de esquema.

### Dónde se registra

- `DataAccess::create()`, `update()` y `delete()` llaman a un
  `ActivityRecorderInterface` (en `Access/Contract`, parámetro opcional al final
  del constructor), dentro de la misma transacción que la escritura.
- `updated` solo se registra si hay diferencia real (`ValueComparator`).
- El recorder consulta el interruptor de la entidad (`EntityMeta`); apagado, no
  escribe nada.
- Un cambio hecho por una regla lleva al actor Sistema y el `rule_id`. Un
  contexto por request, fijado por `AutomationEngine` mientras ejecuta una
  regla, le dice al recorder cuál está activa.
- SQL solo en `Infrastructure/Persistence/PdoActivityGateway.php`, agregado a
  `ConnectionIsolationPass::ALLOWED`.

### Comentarios

- Usuario: `EntityCommentController`, POST `/entities/{type}/{id}/comments`.
  Exige leer el registro. Un comentario propio se puede borrar (lógico).
- Automatización: acción de reglas `addComment`, con texto que admite
  expresiones. Resuelve el registro destino igual que `updateRecord`
  (`relation` y `entity` para el padre polimórfico). Se actualizan el
  validador y la operación correspondiente de Setup IA.

### Privacidad

`DataPrivacy::anonymizePersonalData()` reemplaza el `body` de los comentarios
del registro anonimizado por letras X (una por carácter). La entrada queda
(quién y cuándo), el texto no. Se implementa junto con los comentarios (fase 2).

## Pantalla

`entity/detail.html.twig`: el detalle pasa a dos columnas en pantallas anchas.
Izquierda: detalle, franja de auditoría y paneles de relacionados (ancho
actual). Derecha: tarjeta "Historial", con el cuadro de comentario arriba y las
entradas de la más nueva a la más antigua, 20 por página con "Ver más". En
pantallas angostas la columna baja debajo del detalle. Todo texto por `label()`,
con tuteo (regla 14).

## Fases

1. **Cimientos**: migración, `schema.sql`, gateway, `ActivityLog`, recorder,
   interruptor por entidad. Registra creado, actualizado y borrado; columna de
   solo lectura.
2. **Comentarios de usuario**: controlador, formulario, borrado del propio
   comentario, vaciado por anonimización.
3. **Automatizaciones**: acción `addComment`, contexto de regla, validador,
   Setup IA y docs.
4. **Opcional**: `GET/POST /api/entities/{type}/{id}/activity` y feed global.

## Migración (regla 15)

`database/migraciones/94-historial-de-actividad.sql`:
`CREATE TABLE IF NOT EXISTS xplaya_record_activity` (idempotente), columna del
interruptor en `xplaya_entity_definition` (no idempotente: avisarlo en el
comentario del archivo) y el apagado de `Label`, `Parameter` y `Moneda`.
`database/schema.sql` se actualiza con la forma final.

## Pruebas

- Unitarias: diff de cambios reales, filtro por campos legibles.
- Integración (`ActivityTest`): creado/actualizado/borrado, ningún registro en
  un update sin cambios, rollback atómico, lectura bloqueada sin acceso al
  registro, entidad con interruptor apagado, comentario de regla, anonimización.
- `deptrac` y `lint:container`.
