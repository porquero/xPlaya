# 68 · Campo "Link" con plantillas (mailto/tel/url/whatsapp) y patrón de validación (regex) — B035

## Pedido de Cristian (verbatim, reportado en vivo)

> Volvamos a los campos de entidades. En relación a UX estos deben soportar
> todo tipo de dato. Ya he explicado algunos casos para campos tipo link,
> ver ESTADO.md:B035, docs/42. Implementar lo que está pendiente según lo
> indicado en esos documentos.
>
> Amplía también la opción de agregar la opción de patrones de validación
> para campos tipo string o text. Para validar formato de ingreso por
> parte de usuario, usando regex
>
> El manejo de campos debe ser escalable. En el futuro puede soportar
> otros tipos de campos que por ejemplo, en el modo ver detalle un campo
> tipo Link:video se visualice como reproductor html5

Tres pedidos en un mismo mensaje, tratados como tres piezas independientes
más abajo.

## Qué había antes

docs/42 había introducido `FieldFormat` (`Phone`/`Email`/`Url`) como un eje
ortogonal a `FieldType`, solo para `String`, sin cambiar el storage físico
(sigue siendo `VARCHAR`). El caso `Url` (etiqueta "Web" en el selector
"Tipo") validaba con `FILTER_VALIDATE_URL` sin más matices — cualquier URL
con esquema explícito pasaba, sin distinguir "esto es un teléfono" de
"esto es un correo" de "esto es un sitio web". B035 (ESTADO.md) quedó
anotado como pendiente exactamente por esto: Cristian ya había señalado
que un campo "tipo link" necesita plantillas concretas (`mailto:`, `tel:`,
`https://`, WhatsApp), no un solo formato genérico de URL. También había
quedado registrado en docs/42 que una UI de "dos selects dependientes"
(elegir un tipo genérico y después un formato esperado) "no es cómoda" —
restricción de diseño que esta ronda tuvo que respetar.

No existía ningún mecanismo para validar el FORMATO de ingreso de un
campo String/Text más allá de los tres `FieldFormat` ya canjeados
(Teléfono/Correo/Web) — un campo que necesitara, por ejemplo, un patrón de
código interno (`AB123456`) no tenía forma de exigirlo del lado del
servidor.

## Qué se hizo

### 1. Renombre "Web" → "Link", con plantilla obligatoria (B035)

- `Access/Meta/FieldFormat.php`: `case Url = 'url';` pasa a
  `case Link = 'url';` — **mismo valor de storage**, así que ninguna fila
  ya guardada necesita tocarse (ver la migración más abajo, que solo
  agrega columnas, nunca reescribe `format`).
- `Access/Meta/LinkTemplate.php` (enum nuevo): `Mailto`, `Tel`, `Url`,
  `Whatsapp` — el segundo eje que decide, dentro de un campo `Link`, qué
  clase de enlace es. Deliberadamente separado de `FieldFormat` en vez de
  agregar cuatro casos nuevos ahí: `FieldFormat` sigue significando
  "¿aplica una validación de formato a este `String`?", `LinkTemplate`
  decide "¿cuál, de las variantes de Link?" — la misma separación de
  incumbencias que ya existía entre `FieldType` y `FieldFormat` en
  docs/42.
- `FieldDefinition::$linkTemplate` (`?LinkTemplate`, al final del
  constructor — mismo motivo posicional que `$enumSourceEntity`/
  `$computed`: todo `*Definition` de código y `DbEntityMetaProvider`
  llaman a este constructor posicionalmente).
- `Admin\SchemaSynchronizer::addField()` exige `linkTemplate` para todo
  campo `Link` NUEVO (`InvalidArgumentException` si falta) y, a la
  inversa, rechaza `linkTemplate` en cualquier campo que no sea `Link`.
  Una fila `Link` sembrada ANTES de esta ronda (con `linkTemplate` NULL)
  no puede volver a crearse así — la única forma de tener NULL ahí de acá
  en más es haber existido antes de B035.
- `Access\RowMapper::assertFormat()` resuelve la validación según la
  plantilla: `Url` exige `FILTER_VALIDATE_URL` (esquema explícito,
  igual que el viejo "Web"), `Mailto` usa `FILTER_VALIDATE_EMAIL`, y
  `Tel`/`Whatsapp` reusan el mismo regex permisivo que ya validaba
  Teléfono (`PHONE_PATTERN`, extraído a una constante compartida). Un
  campo `Link` sin `linkTemplate` (fila pre-B035) se trata como
  `LinkTemplate::Url` — el comportamiento que ya tenía.
- `Access\Exception\InvalidFieldFormatException`: el mensaje "se esperaba
  ___" ahora depende de la plantilla (correo/teléfono/URL), no de un texto
  fijo para `Url`.
- `Http\EntityFormFields`: el widget del `<input>` sigue siendo
  `email`/`tel`/`url` según la plantilla — mismo criterio que ya usaban
  Teléfono/Correo.
- `Http\Controller\EntityDetailPageController::fieldFormats()`: en vez de
  usar `$field->format->value` crudo, resuelve una etiqueta semántica de
  render (`phone`/`email`/`url`/`whatsapp`) según la plantilla.
  `entity/detail.html.twig` gana una rama nueva para `whatsapp` que arma
  `https://wa.me/` + el valor limpiado de espacios/guiones/paréntesis/"+"
  (vía un encadenado de `|replace` de Twig — no hizo falta ninguna
  extensión de Twig nueva).
- `Http\Controller\SchemaAddFieldPageController`: `UI_TYPES['url']` pasa a
  `UI_TYPES['link']` (etiqueta "Link"). El formulario "Nuevo campo"
  (`field_new.html.twig`) sigue mostrando una ÚNICA entrada "Tipo" —
  elegir "Link" revela un `<select>` "Plantilla" (mailto/tel/web/
  WhatsApp) — **nunca dos selects dependientes**, el patrón que Cristian
  había rechazado explícitamente en docs/42.

### 2. Patrón de validación (regex) para String/Text

- `FieldDefinition::$validationPattern` (`?string`, al final del
  constructor): una expresión regular SIN delimitadores (el administrador
  escribe `^[A-Z]{2}\d{6}$`, no `#^[A-Z]{2}\d{6}$#`). Eje **totalmente
  independiente** de `$format`/`$linkTemplate` — un campo puede tener los
  dos a la vez (por ejemplo, un Correo que además debe pertenecer a un
  dominio puntual) o el patrón solo, sin ningún `$format`.
- `Admin\SchemaSynchronizer::addField()` valida, antes de guardar:
  - que el tipo sea `String` o `Text` (rechaza cualquier otro con
    `InvalidArgumentException`);
  - que el patrón no supere 255 caracteres;
  - que el patrón COMPILE como regex real
    (`@preg_match('#' . $pattern . '#u', '')`) — un patrón mal escrito se
    rechaza al crear el campo, no en el primer intento de guardado de un
    registro cualquiera.
- `Access\Exception\InvalidFieldPatternException` (nueva): mensaje
  genérico ("El campo '{$field}' no tiene el formato esperado.") que
  **deliberadamente no cita el patrón crudo** — no tiene sentido mostrarle
  a un usuario final una expresión regular.
- `Access\RowMapper::assertPattern()` (nuevo, privado): aplica el patrón
  en cada guardado (`toColumns()`), con el mismo criterio de "vacío/null
  nunca se valida" que ya regía para `$format` — un campo con patrón
  sigue siendo opcional como cualquier otro si no es `Requerido`.
- Sin ninguna UI para EDITAR el patrón de un campo ya creado — mismo
  criterio que el resto de los ejes de `FieldDefinition` (formato,
  `linkTemplate`, tipo, nombre lógico): frozen after creation, ver
  `SchemaEditFieldPageController`.

### 3. Escalabilidad (arquitectura, sin código nuevo)

Cristian pidió explícitamente que el manejo de campos "sea escalable",
dando como ejemplo un futuro hipotético "Link:video" que se vería, en el
detalle, como un reproductor HTML5. **No se implementó ningún campo de
video** — no fue un pedido concreto, solo una demostración de que el
diseño actual escala sin fricción. `LinkTemplate` documenta esto en su
propio docblock, sin código, señalando los cuatro lugares exactos que un
caso `Video` futuro tendría que tocar (los mismos cuatro que ya
distinguen `Mailto`/`Tel`/`Url`/`Whatsapp` hoy):

1. `Access\RowMapper::assertFormat()` — qué hace válido un valor.
2. `Http\EntityFormFields` — qué widget de `<input>` usa el formulario.
3. `Http\Controller\EntityDetailPageController::fieldFormats()` — cómo se
   renderiza en modo ver (un `Video` necesitaría, ahí, una rama nueva en
   `entity/detail.html.twig` con un `<video>` en vez de un `<a>`).
4. `Http\Controller\SchemaAddFieldPageController::LINK_TEMPLATE_LABELS` —
   la etiqueta en español que ve el administrador.

Ninguno de los cuatro es un cambio de arquitectura — agregar un caso a un
enum y una rama `match` en cada uno de esos cuatro lugares, sin tocar
`FieldDefinition`, `SchemaSynchronizer::addField()` ni el resto del motor.

## Qué NO se tocó (fuera de alcance, a propósito)

- **Ningún campo tipo video ni reproductor HTML5** — solo se documentó el
  patrón de extensión, como pidió Cristian ("puede soportar", no "debe
  soportar ahora").
- **Teléfono y Correo** (`FieldFormat::Phone`/`Email`) quedan intactos,
  como opciones de "Tipo" separadas — B035 solo reorganiza lo que antes
  era "Web", nunca los otros dos formatos.
- **Sin UI para editar** `linkTemplate`/`validationPattern` de un campo ya
  creado — mismo criterio de "frozen after creation" que el resto de
  `FieldDefinition`.
- **Sin backfill de datos** — el `ALTER TABLE` solo agrega dos columnas
  `NULL`, ninguna fila existente cambia de valor.

## Tests nuevos

`backend/tests/Unit/Access/RowMapperTest.php` (PHP puro, sin base — no
existía ningún test de `RowMapper` antes de esta ronda, corrible con
`vendor/bin/phpunit --filter RowMapperTest` sin necesitar MariaDB):

- Las cuatro `LinkTemplate` (`Mailto`/`Tel`/`Url`/`Whatsapp`), caso válido
  e inválido de cada una.
- Un campo `Link` sin plantilla se valida como `LinkTemplate::Url`
  (retrocompatibilidad con una fila pre-B035).
- El patrón de validación acepta un valor que matchea y rechaza uno que
  no.
- Vacío/null nunca se valida contra el patrón (mismo criterio que
  `$format`).
- Formato y patrón combinados en el mismo campo.
- Un patrón sin ningún `$format` (la forma genérica, para cualquier campo
  de texto).

`backend/tests/Integration/SchemaSynchronizerTest.php` (requieren MariaDB
real — no se pudieron correr desde este lado del puente, solo `php -l`):

- `test_a_link_template_without_link_format_is_rejected`
- `test_a_link_field_without_a_template_is_rejected`
- `test_a_validation_pattern_is_rejected_on_a_field_type_other_than_string_or_text`
- `test_an_invalid_regex_pattern_is_rejected_before_touching_the_database`
- `test_a_validation_pattern_longer_than_255_characters_is_rejected`
- `test_a_link_field_with_a_template_persists_and_round_trips`
- `test_a_validation_pattern_persists_and_round_trips`
- `test_a_link_field_with_a_template_is_enforced_through_the_real_create_path`
- `test_a_validation_pattern_is_enforced_through_the_real_create_path`

## Qué falta para probarlo

- Cristian debe correr `vendor/bin/phpunit --filter RowMapperTest`
  (no necesita MariaDB) y la suite completa de `SchemaSynchronizerTest`
  (sí la necesita) — no hay forma de correr PHPUnit ni arrancar el kernel
  de Symfony desde este lado del puente al dispositivo.
- Correr la migración
  `database/migraciones/68-link-y-patron-de-validacion.sql` contra
  cualquier base ya existente (regla 15 — `ALTER TABLE ADD COLUMN`, no
  idempotente).
- Confirmar en el navegador: crear un campo "Link" con cada plantilla
  (Mailto/Tel/Url/WhatsApp) y ver que el selector "Tipo" nunca ofrece dos
  selects dependientes, que la vista de detalle arma el link correcto
  para cada plantilla (incluido `wa.me/` para WhatsApp), y que guardar un
  valor que no matchea el patrón de validación de un campo lo rechaza con
  un mensaje que no expone la expresión regular.

## Ajuste posterior: el patrón de validación se puede editar

Pedido: el patrón de validación (por ejemplo el formato de un RUT) se definía solo al crear el campo y no se podía ver ni cambiar después. Ahora "Editar campo" lo muestra, para campos de texto corto y largo, y permite cambiarlo o quitarlo cuando se quiera (`Admin/SchemaSynchronizer::setFieldValidationPattern()`, mismas validaciones que al crear: compila como expresión regular, máximo 255 caracteres, solo texto). Es metadata pura, sin cambio de esquema ni migración. Vale para lo que se guarde de ahí en adelante: los registros ya guardados no se revisan. La plantilla del Link sigue congelada tras crear el campo.
