---
title: Formularios — campos de solo lectura y diff de cambios reales
fecha: 2026-09-09
estado: implementado, sin commitear
---

# 0. Qué reportó Cristian

Prueba en vivo: dejar `Account.industry` como solo lectura (`can_read=1, can_edit=0`, vía la pantalla
de docs/32) para un rol. Resultado esperado: el campo se ve pero no se puede tocar. Resultado real: el
campo seguía apareciendo como `<input>` habilitado y, aunque el usuario no lo modificara, **cualquier**
guardado de ese formulario fallaba — incluso cambios en otros campos que sí eran editables.

Tres pedidos explícitos, todos generalizables (no específicos de `industry`):

1. Si el formulario se envía sin ningún cambio real, no llamar a `update()` — mostrar un aviso tipo
   "no realizaste ninguna modificación" en vez de error o de un guardado silencioso.
2. Si el actor no tiene acceso al campo, no mostrarlo en absoluto.
3. Evaluar enviar solo los campos realmente modificados, comparando contra el dato original.

Con una restricción explícita: **la validación en servidor se mantiene igual** — el fix es agregar
comportamiento en la vista/controlador, no relajar lo que `DataAccess::update()` ya rechaza.

# 1. La causa raíz

Dos piezas separadas, cada una razonable por sí sola, que se combinan mal:

- `RowMapper::toColumns()` (`Access/RowMapper.php`) rechaza la actualización COMPLETA si el payload
  trae una sola clave fuera de `$editableFields` — sin mirar si el valor cambió. Es la autoridad real
  (regla 1) y sigue siéndolo después de esta ronda.
- `EntityFormFields::build()` (docs/14 §3) era **deliberadamente optimista**: no consultaba
  editabilidad al armar el formulario, confiando en que `update()` iba a rechazar en el momento de
  escribir. El propio docblock de docs/14 §3 documentaba esto como aceptado porque, en `seed_demo.sql`,
  ningún rol quedaba en la situación de "puede leer pero no editar" sobre `Account` — con la pantalla
  de administración de permisos (docs/32) recién construida, esa situación pasó de teórica a un click
  de distancia, y el navegador reenvía el valor actual de **todo** input habilitado, lo haya tocado el
  usuario o no. Un campo de solo lectura habilitado en el formulario garantiza, entonces, que la
  próxima actualización de cualquier otro campo del mismo registro falle.

# 2. Dos métodos nuevos de solo lectura en `DataAccess`

`editableFieldNames(string $entityType, string $id, UserContext $actor): array` y
`creatableFieldNames(string $entityType, UserContext $actor): array`, agregados a
`DataAccessInterface` y `DataAccess` (regla 1: la vista no puede resolver esto por su cuenta llamando
a `ScopeResolver`/`FieldSecurity` directamente, sería lógica de ACL fuera del único punto de entrada).

`editableFieldNames()` repite, a propósito, la misma resolución de fila+rol que `update()` ya hace
(`ScopeResolver::rolesWithAccessToRow()`, regla 2 — el enmascarado depende de los roles con acceso a
ESA fila puntual, nunca de la lista completa de roles del actor) y devuelve `[]` en toda situación de
"sin acceso" — sin permiso de Edit, fila inexistente, o ningún rol con acceso a esa fila — el mismo
criterio de "vacío en vez de excepción" que usa `find()` al devolver `null`. Deliberadamente NO
comparte una función privada con `update()`: son dos cálculos cortos e independientemente legibles,
mismo criterio que ya separa `list()`'s `$readableForFilters` de `maskRow()` en vez de fusionarlos.
`creatableFieldNames()` espeja lo mismo para Create, donde no hay fila que resolver.

# 3. `EntityFormFields` deja de ser optimista

`EntityFormField` gana `bool $editable = true`. Es la única bandera de todo el motor que la propia
vista SÍ hace cumplir (a diferencia del resto de flags de presentación, que son puramente
informativas) — precisamente porque dejarla optimista era el bug.

`EntityFormFields::build()` recibe ahora `array $editableFields = []` y `bool $recordExists = false`.
Con esos dos datos, cada campo cae en uno de tres casos:

- **No aparece en `$currentValues`** (con `recordExists=true`): el actor no puede ni siquiera LEER
  este campo en esta fila (`RowMapper::toPayload()` ya lo omite del payload, no lo manda en `null`) —
  se omite del formulario por completo. En un formulario de alta, en cambio, `$currentValues` está
  vacío para TODO campo por definición, así que esa misma ausencia no significa nada — el campo se
  muestra igual.
- **Aparece pero no está en `$editableFields`**: en un registro existente se muestra como texto de
  solo lectura (tiene un valor real que vale la pena ver); en un formulario de alta se omite
  directamente — un campo que el actor no puede crear jamás va a tener nada que mostrar ahí.
- **Editable**: sin cambios, el `<input>` de siempre.

Ambos controladores (`EntityCreatePageController`, `EntityEditPageController`) calculan
`creatableFieldNames()`/`editableFieldNames()` una vez por request y se lo pasan a `build()` en cada
punto donde renderizan el formulario (GET en blanco, GET de edición, y el re-render tras un error de
POST).

# 4. La vista: ningún `name` para lo no editable

`_form_fields.html.twig` agrega una rama nueva al principio del loop: si `field.editable` es falso,
renderiza el valor como texto plano (`form-control-plaintext`, con un badge "Solo lectura") — **sin
ningún elemento con atributo `name`**. Se eligió esto en vez de un `<input disabled>` porque un campo
deshabilitado todavía podría, en teoría, viajar en el POST bajo algún bug de JS o de un fork del
formulario; la ausencia total del atributo `name` es la única garantía de que el navegador nunca lo
incluye, pase lo que pase.

La rama nueva resuelve el valor mostrado según el tipo de widget: `checkbox` → "Sí"/"No",
`relation`/`select` → la etiqueta resuelta en vez del id crudo (mismo criterio que ya usan las ramas
editables de esos dos widgets), cualquier otro → el valor tal cual.

# 5. `EntityEditPageController::onlyActualChanges()` — el diff

Nuevo método privado: compara `$submitted` (lo que mandó el navegador, ya tipado por
`payloadFromForm()`) contra `$currentRow` (lo que `find()` devolvió antes de renderizar el
formulario) y se queda solo con las claves cuyo valor es distinto — o que ni siquiera están en
`$currentRow` (conservador a propósito: eso puede ser un campo genuinamente nuevo o uno que el actor
no puede leer pero sí escribir; en cualquier caso, la decisión real de si es válido escribirlo sigue
siendo de `update()`, esto solo decide si vale la pena intentarlo). La comparación es `!==` estricta,
segura porque `RowMapper::cast()` y `payloadFromForm()` producen exactamente el mismo tipo por
`FieldType` (`Bool`→`bool`, `Int`→`int`, el resto se queda en string/null).

Si `$changes` queda vacío, el controlador **no llama a `update()`** — re-renderiza el mismo formulario
con `notice: 'No realizaste ninguna modificación.'` (nueva variable, mostrada en `edit.html.twig` con
un `alert-info` junto al `alert-danger` de errores ya existente) y corta ahí. Si no está vacío, se
manda solo `$changes` a `update()` — nunca el payload completo — con exactamente el mismo manejo de
`AccessException` que ya existía (el mensaje de error real de `update()`, capturado y mostrado en el
mismo formulario).

Importante: `$changes` NO se filtra además por `$editableFields` antes de llamar a `update()`. Un
intento real de cambiar un campo que el actor no puede editar sigue llegando a `DataAccess::update()`
tal cual y sigue rechazándose con `FieldNotAllowedException`, exactamente como antes de esta ronda —
es la garantía explícita que pidió Cristian ("la validación en servidor se debe mantener").

# 6. Verificación

Sin acceso a PHP/Composer/phpunit/deptrac en el entorno donde se escribió esto (mismo límite que el
resto de esta sesión, docs/06) — verificación hecha por lectura de código y balance de llaves/paréntesis
(y, en las plantillas, de bloques `{% %}`) en cada archivo tocado.

Tests nuevos:

- `backend/tests/Integration/DataAccessTest.php` (+6 tests, mismas fixtures que el resto del archivo —
  `matias`/Sales Rep, `ignacio`/Finance Analyst con la excepción existente de `Account.creditLimit`,
  `camila`/Administrator): `editableFieldNames()` excluye un campo no editable para el rol, es vacío
  sin acceso de Edit, es vacío para una fila inexistente, refleja una excepción de campo explícita;
  `creatableFieldNames()` excluye un campo no editable y es vacío sin permiso de Create.
- `backend/tests/Unit/Http/EntityFormFieldsTest.php` (nuevo, mismo patrón sin kernel que
  `MenuBuilderTest.php` — un `EntityMeta` armado a mano, un `LabelGatewayInterface` fake): un campo
  fuera de `$editableFields` se muestra de solo lectura en un registro existente y se omite en uno
  nuevo; un campo ausente de `$currentValues` se omite en un registro existente pero se muestra igual
  en uno nuevo en blanco; el `<select>` de usuario asignado y el widget de relación respetan
  `editable` igual que el resto.

Falta que Cristian corra `phpunit`/`deptrac` reales y, sobre todo, repita en el navegador el escenario
exacto que reportó: marcar `Account.industry` como solo lectura para un rol y confirmar que (a) el
campo aparece de solo lectura, no como input, y (b) un guardado que modifica otro campo del mismo
registro ahora funciona.

# 7. Lo que queda fuera

Sin cambios al motor de permisos en sí — `RowMapper::toColumns()` sigue siendo tan estricto como
antes, a propósito. `EntityCreatePageController` no tiene un diff equivalente al de edición porque no
tiene sentido: un alta siempre es "todo nuevo", no hay `$currentRow` contra el cual comparar. El
docblock de `EntityFormFields.php` (docs/14 §3) queda actualizado para reflejar este cambio de postura
— ver también la nota agregada a `docs/14-entity-manager-generico.md` §3.
