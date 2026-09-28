# 70 — Campos "Fecha" y "Hora", precisión "Solo mes y año", y formato de visualización global (B045)

## Pedido de Cristian (verbatim, reportado en vivo)

> Veo que en las opciones de tipo de campo de entidad solo está el campo
> fecha y hora.
>
> Acá tengo un dilema, en desarrollos anteriores he tenido que implementar
> diferente tipos de formatos para fecha, casos como:
>
> * Fecha
> * Fecha y hora
> * Hora
> * Fecha, solo mes y año
>
> No creo que la mejor opción sea crear un campo para cada caso. Estoy
> pensando en usar el patrón que usamos para link, un campo fecha con
> configuración de formato.
>
> Analiza esto antes de tomar una decisión de implementación.

Se presentó un análisis (ver "Qué se evaluó" abajo) con dos caminos —
reusar el patrón de Link (una sola columna DATETIME + una pista de
formato) o tres `FieldType` reales (DATE/TIME/DATETIME) — y Cristian
eligió el segundo, explícitamente: "FieldType nuevos por tipo".

Durante la implementación surgió una pregunta de alcance adicional (hoy
ningún campo de fecha, ni el DateTime existente, tenía formato de
visualización propio — se mostraba el string crudo de la base en listado y
detalle). Se le preguntó a Cristian si sumar eso también, y su respuesta,
verbatim: "Incluir formato de visualización el cual debe ser definido en
admin/settings" — de ahí sale la segunda mitad de este cambio.

## Qué se evaluó

`Access\Meta\FieldFormat` (Teléfono/Correo/Link) es válido como "una sola
columna + una pista de formato" únicamente porque las tres variantes
comparten storage IDÉNTICO — un VARCHAR, sin excepción. Un Link:mailto y
un Link:tel son, para MySQL/MariaDB, la misma columna. Fecha/Hora/Fecha y
hora NO comparten esa propiedad: una fecha sin hora y una hora sin fecha
necesitan columnas físicas distintas (DATE/TIME) para no arrastrar un
componente que la captura nunca tuvo — una "Fecha" guardada en una columna
DATETIME de todas formas necesita decidir qué hora inventarle en cada
fila, y una "Hora" en esa misma columna necesita decidir qué fecha. El
costo real de reusar Link (un solo `FieldType::DateTime` + una pista) era
más chico en archivos tocados, pero perdía columnas auto-documentadas
(`DESCRIBE tabla` mostraría DATETIME para lo que en realidad es solo una
hora) y compatibilidad nativa con funciones de fecha/hora de SQL sobre esa
columna.

El único caso que SÍ comparte columna es "Fecha completa" vs. "Solo mes y
año" — las dos son, físicamente, un DATE (la segunda con el día siempre en
"01"). Por eso esta precisión se resuelve como una pista de formato
(`Access\Meta\DatePrecision`), exactamente el patrón de `FieldFormat`, y NO
como un cuarto `FieldType`.

## Qué se hizo

**`Access\Meta\FieldType`**: dos casos nuevos, `Date = 'date'` y
`Time = 'time'`, junto al `DateTime` ya existente.
`Infrastructure\Persistence\SchemaGateway::sqlTypeFor()` los mapea a
`DATE`/`TIME` reales — cada campo nuevo de estos tipos corre su propio
`ALTER TABLE ADD COLUMN`, igual que cualquier otro tipo.

**`Access\Meta\DatePrecision`** (enum nuevo: `Full`/`MonthYear`) — eje
ortogonal a `FieldType`, solo tiene sentido cuando el tipo es `Date`
(`Admin\SchemaSynchronizer::addField()` lo valida, igual que ya hace con
`FieldFormat`/`LinkTemplate`). A diferencia de una `LinkTemplate` (que SÍ
es obligatoria para todo Link nuevo), acá un valor ausente nunca se
rechaza: se completa solo con `Full` — no hay ninguna ambigüedad real que
justifique forzar la elección. Congelada para siempre tras crear el campo
(mismo criterio que `$linkTemplate`/`$validationPattern`, regla 11 de
facto): cambiarla después dejaría registros viejos mostrándose con la
precisión equivocada sin que ningún dato haya cambiado —
`field_edit.html.twig` no la ofrece, igual que ya no ofrece esas otras
dos.

**`FieldDefinition::$datePrecision`** (`?DatePrecision`, al final del
constructor, mismo motivo posicional que `$helpText`/`$linkTemplate`).

**Widget del formulario de alta/edición de un registro**
(`Http\EntityFormFields::build()`): `Date` con precisión `Full` (o sin
elegir nada — cualquier Date sembrado antes de B045, si lo hubiera, se
trata como `Full`) usa `<input type="date">`; con `MonthYear` usa
`<input type="month">`; `Time` usa `<input type="time">`. Un
`<input type="month">` exige su valor en `'YYYY-MM'`, sin día — la columna
sigue guardando `'YYYY-MM-DD'` (día siempre "01"), así que
`EntityFormFields::build()` recorta el día SOLO para mostrarlo en ese
widget puntual, y `Http\Controller\{EntityCreatePage,EntityEditPage}Controller::payloadFromForm()`
hace el camino inverso al guardar (le vuelve a agregar `'-01'`) — el mismo
tipo de round-trip que ya hacía falta para otros widgets nativos.

**Formato de visualización global** (la segunda mitad del pedido,
"definido en admin/settings"): dos enums nuevos,
`Access\Meta\DateDisplayFormat` (`Dmy`/`Mdy`/`Ymd`) y
`Access\Meta\TimeDisplayFormat` (`H24`/`H12`), cada uno con su propio
`render()` (y `DateDisplayFormat::renderMonthYear()` para la precisión
"Solo mes y año") — funciones puras, nunca revientan ante un valor crudo
que no calce, lo devuelven tal cual llegó. Dos columnas nuevas en
`xplaya_system_setting` (`date_format`/`time_format`, mismo molde exacto
que `base_currency_id` de B036 — fila única, upsert), con su propio
find/save en `SystemSettingGatewayInterface`/`PdoSystemSettingGateway` y
su getter/setter en `Admin\SystemSettingsAdministrator`. A diferencia de
la moneda base (que nunca inventa un default — no hay una entidad que
consultar), acá SÍ hay uno razonable sin ninguna ambigüedad:
`getDateFormat()`/`getTimeFormat()` caen a `Ymd`/`H24` cuando nunca se
configuró nada, porque listado/detalle necesitan mostrar algo ya mismo.
Nueva card "Formato de fecha y hora" en `/admin/settings`
(`Http\Controller\SystemSettingsPageController`,
`admin/settings/index.html.twig`) — cada card de esa pantalla se guarda
con su propio POST independiente (mismo criterio ya usado desde B036), así
que cada `<form>` manda, ocultos, los valores que NO edita, para que
guardar "Moneda base" nunca borre "Formato de fecha"/"Formato de hora" y
viceversa.

Se aplica en **listado y detalle de cualquier entidad**
(`Http\Controller\{EntityListPage,EntityDetailPage}Controller::dateDisplayValues()`,
duplicado entre los dos — mismo criterio que `fieldFormats()`/
`enumLabels()` ya duplicados entre esas dos clases) para TODO campo
`Date`/`Time`/`DateTime`, incluido el `DateTime` que ya existía antes de
este cambio (por ejemplo `Task.dateEnd`, un campo de código) — pedido
explícito de Cristian. **Nunca en el formulario de alta/edición**, que
sigue usando el `<input>` nativo del navegador con el valor crudo (el
selector nativo del navegador ya muestra la fecha en el formato local del
sistema operativo del usuario — duplicar ahí el formato elegido en
`/admin/settings` no aporta nada y complicaría el guardado).

**Otros dos puntos que no avisan solos si se olvidan** (identificados en
el análisis previo a la implementación):

- `Access\DataPrivacy::anonymizedValueFor()` — un `match` con `default`
  (no exhaustivo): sin agregar `Date`/`Time` explícitamente, un campo de
  alguno de estos dos tipos marcado como dato personal y NOT NULL habría
  caído en el placeholder genérico `"[Anonymized:id]"`, que una columna
  DATE/TIME real rechaza de lleno al guardar. Agregados explícitamente:
  `'1970-01-01'`/`'00:00:00'`.
- `Admin\SchemaSynchronizer::SUPPORTED_TYPE_TRANSITIONS` — `Date`/`Time`
  suman su propia entrada, igual que `DateTime` ya tenía: solo pueden
  convertirse HACIA `String` (`CAST(... AS CHAR)` es determinista y nunca
  pierde datos), nunca al revés ni entre sí. Ninguno de los dos aparece
  como destino de otro tipo — mismo motivo por el que nada convierte hacia
  `Int`/`Decimal`/`DateTime` desde texto: una fila real podría no ser una
  fecha/hora válida.

**UI de alta de campo** (`Http\Controller\SchemaAddFieldPageController`):
tres entradas independientes en el selector "Tipo" — "Fecha", "Fecha y
hora", "Hora" — con un selector "Precisión" (mismo mecanismo por JS que ya
muestra/oculta "Plantilla" solo para "Link") visible solo cuando "Tipo" es
"Fecha".

## Qué NO se tocó

- **`Access\RowMapper`** — el `match` de `cast()` ya tenía un `default`
  que devuelve el valor tal cual, correcto también para `Date`/`Time` (un
  string, igual que `DateTime` hoy). No hace falta ningún caso nuevo.
- **Formulario de alta/edición de un registro** — nunca aplica el formato
  de visualización global, solo listado/detalle (ver arriba).
- **Vista de detalle de un registro relacionado** (el panel de "registros
  relacionados", B041) — ya no aplicaba `fieldFormats`/`enumLabels`/
  `relationLabels` tampoco (una limitación preexistente, anterior a este
  cambio); extender el formato de fecha ahí queda fuera de este alcance
  por la misma razón.
- **`Command\AddFieldCommand`** (consola) — no ofrecía `$format`/
  `$linkTemplate`/`$validationPattern`/`$helpText` tampoco antes de este
  cambio; un campo `Date` creado por consola nace con precisión `Full` por
  el mismo default que aplica sin elegir nada desde la pantalla web.

## Tests nuevos

`backend/tests/Integration/SchemaSynchronizerTest.php` (requieren MariaDB
real — no se pudieron correr desde este lado del puente, solo `php -l`):

- `test_a_date_field_creates_a_real_date_column`
- `test_a_time_field_creates_a_real_time_column`
- `test_a_date_field_defaults_to_full_precision_when_not_specified`
- `test_a_date_field_with_month_year_precision_persists_and_round_trips`
- `test_date_precision_is_rejected_for_a_non_date_field`
- `test_a_date_field_round_trips_through_the_real_create_and_find_path`
- `test_a_date_field_can_change_type_to_string`

`backend/tests/Integration/SystemSettingsTest.php` (mismo motivo, requieren
MariaDB):

- `test_date_and_time_format_default_when_unconfigured`
- `test_setting_a_date_and_time_format_persists_and_reads_back`
- `test_clearing_the_date_format_with_null_or_blank_both_revert_to_the_default`
- `test_an_unknown_date_format_is_rejected`
- `test_an_unknown_time_format_is_rejected`
- `test_setting_the_date_format_does_not_clear_the_base_currency`

Además, `Access\Meta\DateDisplayFormat::render()`/`renderMonthYear()` y
`TimeDisplayFormat::render()` se verificaron sueltos (PHP puro, sin
framework) contra una batería de casos — incluido un valor corrupto con
dos guiones (`"not-a-date"`), que en un primer intento pasaba el chequeo
de forma y se reordenaba igual mostrando basura en vez de devolverse tal
cual; corregido antes de llegar a ningún consumidor real, cambiando el
chequeo de "tiene tres partes separadas por guión" a una expresión regular
que valida la forma completa (`YYYY-MM-DD`).

## Qué falta para probarlo

- Correr la migración `database/migraciones/70-fecha-hora-y-formato-de-visualizacion.sql`
  contra cualquier base ya existente (regla 15 — `ALTER TABLE ADD COLUMN`,
  no idempotente).
- Correr la suite completa de `SchemaSynchronizerTest`/`SystemSettingsTest`
  (necesita MariaDB) — no hay forma de correr PHPUnit ni arrancar el
  kernel de Symfony desde este lado del puente al dispositivo.
- Confirmar en el navegador: crear un campo "Fecha" (las dos precisiones),
  "Hora" y "Fecha y hora" en cualquier entidad; que el formulario de
  alta/edición de un registro muestre el selector nativo correcto para
  cada uno; que "Solo mes y año" no pida ni muestre el día; que
  `/admin/settings` permita elegir formato de fecha/hora y que listado y
  detalle lo apliquen para esos campos y para cualquier `DateTime` ya
  existente (por ejemplo, el vencimiento de una Tarea); que guardar
  "Moneda base" no borre el formato de fecha/hora elegido, y viceversa.
