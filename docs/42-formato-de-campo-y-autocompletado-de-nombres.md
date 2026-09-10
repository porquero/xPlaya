# 42 — Formato de campo (Teléfono/Correo) y autocompletado de nombre lógico/columna

## Pedido

Verbatim de Cristian: agregar tipos de campo Listas, Teléfono y Correo; y
en la pantalla de alta de campo, un input superior para escribir el nombre
del campo "en su idioma y caracteres especiales" que autocompleta el
nombre lógico en camelCase y la columna física en snake_case (ejemplo
dado: "Dirección de correo" → `direccionDeCorreo` / `direccion_de_correo`),
sin pisar lo ya escrito a mano si el usuario después cambia el nombre.

## Alcance acordado (tras dos rondas de preguntas)

- **Listas queda fuera de esta ronda**, tal cual estaba ya anotado como
  B007 en `ESTADO.md` (catálogo de valores para `Enum`) — no se construye
  acá, sigue pendiente.
- **Teléfono/Correo NO son un `FieldType` nuevo.** Cristian, al ampliar el
  alcance en la segunda pregunta, pidió explícitamente que además de un
  widget de entrada distinto, el modo vista muestre un link clickeable
  (`tel:`/`mailto:`) y que el guardado **rechace** un valor que no calza
  con el formato — tres necesidades reales, pero ninguna que requiera un
  tipo de dato distinto: en la base siguen siendo el mismo `VARCHAR` que
  cualquier `String`. Se implementaron como un nuevo eje ortogonal,
  `Access\Meta\FieldFormat` (`Phone`, `Email`), aplicable solo cuando
  `type === FieldType::String`.
- **Se agrega, además, autocompletado de nombre lógico/columna** a partir
  de un campo "Nombre del campo" nuevo, puro cliente, en la misma pantalla
  de alta.

## Por qué no es un `FieldType` nuevo

Agregar `Phone`/`Email` como casos de `FieldType` hubiera obligado a tocar
`SchemaSynchronizer::SUPPORTED_TYPE_TRANSITIONS` (cambio de tipo,
expand-and-contract), `SchemaGateway::sqlTypeFor()`/`castTypeFor()` (DDL y
casts) y cualquier otro lugar que hace `match` exhaustivo sobre
`FieldType` — todo eso para algo que en almacenamiento es idéntico a
`String`. `FieldFormat` es una propiedad más de `FieldDefinition`
(`?FieldFormat $format = null`), no un tipo: el DDL nunca lo mira
(`addColumn()`/`sqlTypeFor()` siguen viendo solo `FieldType::String`), y
`RowMapper::cast()` tampoco (sigue siendo `default => $value` para
String). Solo tres lugares, todos fuera de la capa de almacenamiento, le
prestan atención: el widget del formulario, el render del detalle, y la
validación al guardar.

## Qué se hizo

**`FieldFormat` (enum, `Access/Meta/`):** dos casos, `Phone`/`Email`.
`FieldDefinition` gana un octavo parámetro, `?FieldFormat $format = null`.

**Persistencia:** columna nueva `format VARCHAR(20) NULL` en
`xplaya_field_definition` (`database/schema.sql`) — sin `CHECK` ni FK, a
propósito (regla 8), la validez del valor la impone
`SchemaSynchronizer::addField()` antes de escribir, no la base.
`SchemaGatewayInterface::insertFieldDefinition()` gana el mismo octavo
parámetro opcional; `SchemaGateway` lo persiste (`?->value`, `NULL` si no
hay formato) y lo lee de vuelta en `findReadyFields()`
(`EntityDefinitionGatewayInterface`), que ahora también selecciona la
columna `format` y la reconstruye como `FieldFormat::from(...)` o `null`.
`Schema\DbEntityMetaProvider::businessFields()` pasa ese valor al
`FieldDefinition` que arma para cada campo administrado.

**Validación en `SchemaSynchronizer::addField()`:** un `format` no-nulo
con cualquier `$type !== FieldType::String` tira `\InvalidArgumentException`
— el único punto de entrada validado (`provisionField()`, usado también
por `createRelation()` para columnas FK, no valida nada nuevo por su
cuenta, confía en que quien lo llama ya pasó por acá o no pasa formato en
absoluto).

**UI de alta de campo (`SchemaAddFieldPageController`/`field_new.html.twig`):**
un `<select name="format">` nuevo ("Ninguno"/"Teléfono"/"Correo
electrónico"), oculto por JS salvo que "Tipo" sea "Texto corto" (mejora
progresiva: si el JS no corre, sigue ahí, y el servidor igual rechaza la
combinación inválida). El controlador parsea `format` con
`FieldFormat::tryFrom()`, rechazando un valor desconocido antes incluso de
llamar a `SchemaSynchronizer::addField()` (que a su vez rechaza la
combinación tipo/formato inválida) — mismo catch existente,
`\LogicException|\InvalidArgumentException`, sin tocarlo.

**Widget de formulario (`Http\EntityFormFields::build()`):** un `String`
con `format` se resuelve ANTES del `match` genérico por `FieldType`
(`FieldFormat` es ortogonal, no un caso más de `FieldType`) y produce un
widget `'tel'`/`'email'`. `entity/_form_fields.html.twig` gana las dos
ramas correspondientes (`<input type="tel">`/`<input type="email">`); el
resto de la plantilla no cambia.

**Render de detalle (`entity/detail.html.twig`):**
`EntityDetailPageController` arma un mapa nuevo, `fieldFormats`
(nombre lógico → `'phone'`/`'email'`, solo para `String` con formato
seteado) y lo pasa a la plantilla. La celda del datagrid, que ya tenía
casos especiales para booleano/vacío, gana dos ramas más: `tel:`/`mailto:`
como link clickeable en vez de texto plano.

**Validación al guardar (`RowMapper::toColumns()`):** primera validación
de FORMA que este motor aplica a un valor de escritura (todo lo anterior
era de PERMISO, no de forma). Se salta si el valor es `null`/`''` — un
Teléfono/Correo sigue siendo un `String` opcional como cualquier otro,
esto solo rechaza un valor PRESENTE que no calza. Correo usa
`filter_var(..., FILTER_VALIDATE_EMAIL)` (la validación de PHP, no un
regex propio); Teléfono usa un regex permisivo
(`/^[+]?[0-9\s\-()]{6,20}$/`) — dígitos, espacios, guiones, paréntesis y
un "+" inicial opcional, sin imponer una cantidad exacta de dígitos ni
código de país. El rechazo tira `InvalidFieldFormatException` (nueva,
extiende `AccessException`) — fluye por el mismo
`catch (AccessException $e)` que `EntityCreatePageController`/
`EntityEditPageController` ya usan para mostrar cualquier otro rechazo,
sin tocar esos controladores. Como `RowMapper::toColumns()` es el paso
compartido de `DataAccess::create()`/`update()`, la validación cubre por
igual el alta/edición humana y la API JSON.

**Autocompletado de nombre lógico/columna (`field_new.html.twig`):** un
input nuevo, "Nombre del campo", SIN atributo `name` (nunca viaja al
servidor, es puro andamiaje de cliente). Corre al SALIR del campo
("blur"), no en cada tecla — evita recalcular con cada carácter mientras
el usuario todavía está escribiendo el nombre completo. En ese momento:
separa acentos (`normalize('NFD')` + regex de marcas diacríticas),
tokeniza en palabras, y arma camelCase para "Nombre lógico" y snake_case
para "Columna física" — pero solo pisa cada uno de esos dos campos si está
VACÍO en ese momento exacto (chequeo de vacío en vivo, no una bandera
"tocado" que se fija la primera vez): si el usuario ya escribió o editó
el nombre lógico o la columna a mano, volver a salir del campo "Nombre
del campo" no se los vuelve a pisar. Mismo estilo de JS (funciones `var`,
sin arrow functions) que el diagrama vivo de "Nueva relación" en
`app.js` — la única otra pantalla de administración de esquema con
autocompletado en vivo — pero vive inline en `field_new.html.twig`, igual
que el script de NOT NULL/valor-por-defecto que ya estaba ahí, en vez de
en `app.js`: los dos scripts son exclusivos de esta única pantalla.

## Selector único de "Tipo" y tercer formato, Web (pedido posterior de Cristian)

Verbatim de Cristian, tras probar la pantalla con los dos `<select>`
separados: *"Esto de seleccionar texto corto y luego formato esperado no
es cómodo. Que todos los tipos posibles queden en Tipo manteniendo la
misma lógica que construiste solo que para el usuario sea más
transparente, es decir, que pueda elegir: texto corto / teléfono / email /
web / numero / decimal — Entre otros. Y el comportamiento establezca
restricciones o comportamientos según tipo"*.

Dos pedidos en uno: (a) un único selector "Tipo" en vez de "Tipo" +
"Formato esperado" condicional, y (b) un tercer formato, **Web**, que
hasta acá estaba deliberadamente fuera de alcance (ver el pedido
original arriba: solo Teléfono/Correo).

**No cambió la arquitectura, solo la presentación.** `FieldFormat` sigue
siendo un eje ortogonal a `FieldType`, y `SchemaSynchronizer::addField()`
sigue recibiendo `$type` y `$format` como dos parámetros separados —
exactamente el mismo contrato de antes. Lo que cambió es
`SchemaAddFieldPageController`: la constante `UI_TYPES` reemplaza a las
dos anteriores (`TYPE_LABELS`+`typeOptions()` y
`FORMAT_LABELS`+`formatOptions()`) con un único mapa "valor de UI" →
`{FieldType, ?FieldFormat, label}` (`string`, `phone`, `email`, `url`,
`int`, `decimal`, `text`, `bool`, `datetime`, en ese orden — el orden que
pidió Cristian, los formatos de texto corto primero, después lo
numérico, el resto al final). El único `<select name="type">` en
`field_new.html.twig` lista las nueve etiquetas de ese mapa; ya no existe
`#format-wrapper` ni su JS de mostrar/ocultar. El POST sigue mandando un
solo campo `type` — el controlador lo busca en `UI_TYPES` y de ahí saca
el `FieldType`/`FieldFormat` reales antes de llamar a `addField()`, igual
que antes decodificaba dos campos por separado.

**`FieldFormat::Url` (`'url'`)** se agregó como tercer caso del enum,
mismo criterio que Phone/Email: aplica solo a `FieldType::String`, cero
cambios de almacenamiento. Las tres puntas que ya distinguían por
formato ganaron su rama:

- `RowMapper::assertFormat()` — `FILTER_VALIDATE_URL`, que exige esquema
  explícito (`http://`/`https://`); un valor sin esquema como
  `"google.com"` no pasa, a propósito, porque el link del detalle
  necesita un href absoluto de verdad.
- `Http\EntityFormFields::build()` — widget `'url'` → `entity/_form_fields.html.twig`
  gana `<input type="url" placeholder="https://">`.
- `entity/detail.html.twig` — tercera rama en la celda del datagrid,
  `<a href="{{ value }}" target="_blank" rel="noopener">` (a diferencia
  de `tel:`/`mailto:`, acá el valor mismo YA es la URL completa, no un
  esquema fijo + el valor).
- `InvalidFieldFormatException` — mensaje nuevo, "una URL (con http:// o
  https://)".

## Qué queda fuera, a propósito

- **Listas** (catálogo de valores para `Enum`) sigue sin construirse —
  B007, sin cambios.
- **Sin edición de formato en un campo ya creado.** `addField()` es el
  único escritor de `format`; no hay pantalla de edición que lo toque
  (mismo criterio que ya aplica al nombre lógico y al tipo, aunque acá no
  hay una razón de corrupción de datos detrás — simplemente no se pidió).
- **El input "Nombre del campo" no fija la etiqueta (i18n) del campo.**
  Las etiquetas administrables (docs/27, docs/37) siguen siendo una
  pantalla aparte; este input solo alimenta nombre lógico/columna, tal
  como se pidió.
- **Sin validación de código de país ni cantidad exacta de dígitos** para
  Teléfono — el regex es deliberadamente permisivo.

## Qué falta para probarlo

`php -l` en los PHP tocados (las dos rondas), `node --check` sobre los dos
bloques de JS inline de `field_new.html.twig`, balance de tags Twig en los
tres templates, y el barrido de `docs/NN` fuera de `.md` — todos corridos
y limpios en ambas rondas. No se corrió `phpunit`/`deptrac` real ni se
probó en el navegador. Antes de darlo por probado hace falta, como admin:

- Abrir "Nuevo campo" y confirmar que "Tipo" es un único selector con las
  nueve opciones (texto corto, teléfono, correo electrónico, web, número
  entero, decimal, texto largo, sí/no, fecha y hora), sin ningún segundo
  selector de formato.
- Agregar un campo con cada uno de los tres formatos (Teléfono, Correo,
  Web), confirmar que el formulario de alta/edición pide cada uno con el
  teclado/tipo correcto (`tel`/`email`/`url`), que el detalle los muestra
  como link clickeable (`tel:`/`mailto:`/la URL tal cual, con
  `target="_blank"`), y que guardar un valor que no calza (por ejemplo
  "abc" en Correo, o "google.com" sin esquema en Web) rechaza el guardado
  con el mensaje correspondiente.
- Probar el autocompletado escribiendo "Dirección de correo" en "Nombre
  del campo" y saliendo del campo (tab o click afuera) con "Nombre
  lógico"/"Columna física" vacíos (debe completar
  `direccionDeCorreo`/`direccion_de_correo`), y de nuevo después de editar
  a mano uno de los dos (no debe pisarlo).
