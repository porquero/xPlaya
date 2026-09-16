# 44 — Marcar un campo como obligatorio también desde la edición

> **Nota (docs/45):** desde "Requerido como regla de negocio", ninguna
> pantalla de administración expone ya el checkbox "Obligatorio (NOT
> NULL)" descripto acá - ni en creación ni en edición de campo. La
> capacidad de este ítem (`SchemaSynchronizer::editField()` con
> `$relaxToNullable`/`$requireNotNull`, y su backfill explícito) sigue
> intacta en el motor, disponible para quien la llame directo, pero quedó
> dormida de cara a la UI: "Requerido" (una regla de negocio, separada de
> `NOT NULL`, hecha cumplir por `Access\RowMapper` en vez de por la base
> de datos) es lo que un administrador ve y usa ahora en su lugar.

## Pedido

"Agregar en las opciones de campos la opción que el administrador indique
si es obligatorio o no." La pantalla de creación de campo
(`field_new.html.twig`) ya tenía un checkbox "Obligatorio (NOT NULL)"
funcionando desde el principio. Investigando, lo que faltaba de verdad
era en la pantalla de EDICIÓN: `field_edit.html.twig` solo mostraba
"Permitir valores nulos" (`SchemaSynchronizer::editField()` solo
aceptaba `$relaxToNullable`, NOT NULL → anulable) — no había forma,
una vez que un campo quedaba anulable, de volver a marcarlo obligatorio
sin pasar por la base de datos a mano. Esa restricción era deliberada y
estaba documentada en el propio código, así que este ítem es la decisión
de habilitar el sentido que faltaba, de forma segura.

## Por qué esta arquitectura

**El problema real que bloqueaba el sentido inverso: filas ya en NULL.**
Relajar NOT NULL → anulable es siempre seguro — ninguna fila puede violar
una restricción que está desapareciendo. Ir al revés no: si ya hay una
fila con el campo en `NULL`, el `ALTER TABLE ... MODIFY COLUMN ... NOT
NULL` falla en modo estricto, o (peor, en modo no estricto) MariaDB
completa esa fila en silencio con un valor implícito (`''`, `0`) — exactamente
la clase de "silencio" que este proyecto ya rechaza en otros lados
(`addField()` exige default explícito para NOT NULL, por la misma razón).

**Backfill explícito, síncrono, antes del `ALTER`.** En vez de dejar que
la base de datos improvise, `editField()` ahora completa primero, con un
`UPDATE ... WHERE columna IS NULL` puntual, cada fila que esté vacía con
el mismo valor por defecto que el administrador ya tiene que dar para que
el campo sea NOT NULL — y recién después corre el `MODIFY COLUMN`. Nunca
hay una ventana en la que la columna sea NOT NULL con una fila inválida
adentro.

**Un método nuevo, no reusar `runBackfillBatch()`.** El motor ya tiene un
backfill — pero es el de `changeFieldType()`: por lotes, resumible,
async vía Messenger, porque castea de una columna vieja a una nueva con
otro tipo y puede tardar. Acá no cambia el tipo, no hay columna nueva, y
`editField()`/`addField()` son operaciones instantáneas por diseño — meterle
un job de por medio para una sola `UPDATE` habría sido la herramienta
equivocada. Por eso `SchemaGatewayInterface` gana un método nuevo,
`backfillNullColumn()`, deliberadamente simple: una sola sentencia, sin
cursor, sin estado que persistir.

**`$requireNotNull` es un parámetro nuevo, no una reinterpretación de
`$relaxToNullable`.** Los dos conviven en `editField()` porque tienen
significado de seguridad distinto: `$relaxToNullable` (NOT NULL →
anulable) siempre corre sin riesgo, `$requireNotNull` (anulable → NOT
NULL) es el que dispara el backfill y por eso exige un default explícito.
La fórmula de nulabilidad quedó simétrica:

```php
$nullable = $field['nullable']
    ? !$requireNotNull
    : $relaxToNullable;
```

Si alguien llamara a `editField()` con los dos flags en `true` a la vez,
gana `$requireNotNull` — terminar en NOT NULL es la resolución menos
sorprendente para quien pidió explícitamente "que sea obligatorio".

**De cara al formulario, esos dos parámetros son un detalle interno — la
UI muestra UN SOLO checkbox.** La primera versión de `field_edit.html.twig`
mostraba un checkbox distinto según el estado actual ("Permitir valores
nulos" si NOT NULL, "Obligatorio" si anulable) — al probarlo, Cristian
señaló que eso confundía más de lo que explicaba: guardar sin tocar nada
hacía que el checkbox "desapareciera" y apareciera el otro en su lugar.
Se corrigió a un solo checkbox, "Obligatorio (NOT NULL)", siempre en el
mismo lugar, marcado o no según el estado actual del campo — tildarlo o
destildarlo expresa directamente el estado final que se quiere.
`SchemaEditFieldPageController` es quien traduce ese único booleano a los
dos parámetros de `editField()` (ver su docblock) — el dominio conserva la
distinción de seguridad, la UI ya no la expone.

**`editField()` pasa de `void` a `int`.** Devuelve la cantidad de filas
que tuvo que backfillear (`0` en cualquier edición que no tense el campo
a NOT NULL). El único llamador, `SchemaEditFieldPageController`, lo usa
para una transparencia mínima: si backfilleó algo, se lo dice al
administrador con un flash message (mismo patrón `success`/`error` que ya
usan los controladores de valores de Enum, docs/43) — nunca se completa
un dato en silencio sin que quien lo pidió se entere de cuántas filas
tocó.

**Un `Enum` administrado (docs/43) y un "Texto largo" quedan afuera del
checkbox, por el mismo motivo de fondo: ninguno de los dos puede tener un
valor por defecto que un `ALTER ... NOT NULL` pueda usar con confianza.**
Un Enum porque ese default no pasa por `RowMapper::assertEnumValue()`
contra su catálogo; un "Texto largo" porque MySQL/MariaDB directamente no
admite `DEFAULT` (salvo `NULL`) en columnas `TEXT` — la restricción ya
existía en `editField()` desde antes de este ítem, para cualquier default.
`editField()` rechaza `$requireNotNull` para `Enum` con un mensaje
explícito; para `Text` no hace falta un mensaje nuevo, porque exigir NOT
NULL sin poder dar default ya cae en el rechazo genérico que `editField()`
tenía de antes ("A NOT NULL field needs an explicit default"). El punto
importante está en la UI: mostrar el checkbox para estos dos tipos sería
ofrecer un control que siempre iba a fallar al guardar — se descubrió
recién probando en el navegador con un campo "Texto largo" (quedó
reportado como "campo tipo string", pero el mensaje de error delataba que
era "Texto largo") — así que `field_edit.html.twig` ahora lo oculta para
los dos tipos, con una leyenda explicando por qué.

## Qué se hizo

- **`Access\Contract\SchemaGatewayInterface`**: método nuevo
  `backfillNullColumn(string $tableName, string $columnName, string
  $value): int` — `UPDATE` puntual `WHERE columna IS NULL`, devuelve
  `rowCount()`.
- **`Infrastructure\Persistence\SchemaGateway`**: implementación directa,
  mismo patrón de `assertIdentifier()` en tabla y columna que ya usa
  `modifyColumn()`.
- **`Admin\SchemaSynchronizer::editField()`**: parámetro nuevo
  `bool $requireNotNull = false` (al final, así ningún llamador existente
  con argumentos nombrados se rompe), fórmula de nulabilidad simétrica,
  llamada a `backfillNullColumn()` antes de `modifyColumn()` únicamente
  cuando el campo pasa de anulable a NOT NULL, y ahora devuelve `int`
  (filas backfilleadas). Docblock reescrito — ya no dice que el sentido
  inverso "no existe", explica cómo funciona.
- **`Http\Controller\SchemaEditFieldPageController`**: lee UN SOLO
  checkbox del POST, `notNull`, y lo traduce a los dos parámetros de
  `editField()`: tildado → `requireNotNull: true, relaxToNullable: false`;
  destildado → al revés. En el `GET` (y al re-mostrar el formulario tras un
  error), `values.notNull` arranca en `!current.nullable` — refleja el
  estado actual, así que guardar sin tocarlo es un no-op. Agrega un flash
  `success` cuando `$backfilled > 0` (patrón ya usado por los
  controladores de Enum, se renderiza solo porque `_app_layout.html.twig`
  ya itera `app.flashes` de forma genérica — cero cambios ahí).
- **`field_edit.html.twig`**: un solo checkbox, "Obligatorio (NOT NULL)",
  siempre en el mismo lugar (salvo para `Enum`/`Text`, ver arriba) — nunca
  dos que se turnan. El hint de "Valor por defecto" se actualiza en vivo
  según ese checkbox (mismo estilo mejora-progresiva que
  `field_new.html.twig`), diciendo si el valor es opcional u obligatorio
  (y que completa filas vacías) según cómo quede el campo.
- **Tests** (`backend/tests/Integration/SchemaSynchronizerTest.php`):
  el test que documentaba "nunca se puede volver a NOT NULL" se renombró
  y se quedó solo con lo que sigue siendo cierto (pedir `relaxToNullable:
  false` no alcanza para tensar el campo — hace falta `requireNotNull:
  true`). Se agregaron casos nuevos: tensar un campo con filas NULL
  existentes y confirmar el backfill exacto (una fila con dato, una sin,
  solo la vacía cambia), tensar sin default explícito (rechazado, igual
  que ya rechazaba `addField()`), pedir `requireNotNull` sobre un campo
  que ya es NOT NULL (no-op, `0` filas backfilleadas), y el rechazo
  explícito para `Enum` y para "Texto largo".

## Qué queda fuera, a propósito

- **Sin confirmación previa de cuántas filas se van a tocar.** El
  administrador ve el resultado (cuántas filas se completaron) recién
  después de guardar, no antes — no hay una vista previa tipo "esto va a
  afectar N filas" antes de confirmar. Si en la práctica hace falta,
  candidato a backlog nuevo.
- **Sin límite de tamaño ni progreso para el backfill.** Es una sola
  sentencia `UPDATE` sin batching — para una tabla con muchísimas filas
  en `NULL` podría tardar y bloquear. Mismo alcance instantáneo que ya
  tiene el resto de `editField()`/`addField()`; si esto se vuelve un
  problema real, el camino ya existe en el motor
  (`runBackfillBatch()`/`changeFieldType()`) pero es deliberadamente otra
  cosa, no se mezcló acá.
- **No toca la creación de campo.** `field_new.html.twig`/`addField()` no
  cambiaron — ya tenían "Obligatorio" funcionando sin este problema,
  porque un campo recién creado no tiene filas previas que backfillear.

## Qué falta para probarlo

`php -l` en los 4 PHP tocados, balance de tags Twig y `node --check` sobre
el bloque de JS nuevo en `field_edit.html.twig`, barrido de `docs/NN`
fuera de `.md` — todos corridos y limpios. Tests actualizados/nuevos en
`SchemaSynchronizerTest.php` como se detalla arriba. No se corrió
`phpunit` real contra una base de verdad (sin `vendor/` instalado en este
entorno). Antes de dar el ítem por probado hace falta, como admin:

- Entrar a editar un campo anulable existente y confirmar que aparece
  "Obligatorio (NOT NULL)" destildado.
- Dejar el campo en `NULL` en un par de registros a propósito, tildar
  "Obligatorio" con un valor por defecto, guardar, y confirmar el
  mensaje de "se completaron N fila(s)" — y que esos registros muestran
  ahora el valor por defecto en el detalle. Volver a entrar a editarlo y
  confirmar que el checkbox aparece tildado.
- Confirmar que tensar sin poner un valor por defecto rechaza el guardado
  con el mismo mensaje que ya usa `addField()`.
- Destildar "Obligatorio" en un campo NOT NULL y confirmar que queda
  anulable — y que se lo puede volver a tildar después, desde la misma
  pantalla.
- Confirmar que un campo `Enum` y uno "Texto largo" no muestran el
  checkbox en absoluto, solo la leyenda explicando por qué.
