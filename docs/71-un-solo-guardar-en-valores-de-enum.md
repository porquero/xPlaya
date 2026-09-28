# 71 · Un solo "Guardar" en la pantalla "Valores" de un campo Lista — B046

## Pedido de Cristian (verbatim, reportado en vivo)

> Error mío y encontré la razón. Problema de UX, te explico y envío
> captura:
> - Hay un botón superior "Guardar"
> - Hay un botón "Guardar" para cada valor
>
> Pensando rápido, el botón superior, al menos debiera poder guardar la
> modificación del valor. Pero creo que es mejor una redistribución del
> formulario de la siguiente manera:
>
> | Origen de las opciones            | [lista] |   |
> |------------------------------------|---------|---|
> | **Valores**                        |         |   |
> | Lista de valores ya cargados        |         |   |
> | Acá linea para agregar más campos   |         |   |
> |                                     |         |   |
> | Solo acá botón "Guardar"            |         |   |

Este pedido surgió investigando un reporte previo ("al agregar un emoji a
una etiqueta de un valor de Lista, se borra al guardar") que resultó ser
exactamente esto: Cristian tocó el botón "Guardar" equivocado (el de
"Origen de las opciones", arriba de todo) en vez del botón "Guardar" de
la fila que estaba editando — con tres botones "Guardar" distintos en la
misma pantalla, la confusión era esperable, no un error de él.

## Qué había antes

La pantalla `/admin/schema/entities/{entity}/fields/{field}/enum-values`
tenía TRES formularios independientes, cada uno con su propio botón
"Guardar" (o similar):

1. "Origen de las opciones" - un `<select>` + "Guardar" (sin relación con
   el catálogo manual).
2. Una fila POR VALOR ya cargado, cada una con su propio `<input>` de
   etiqueta + su propio botón "Guardar" chico (`SchemaFieldEnumValueEditController`,
   un POST por fila).
3. "Agregar valor" - un formulario aparte con Etiqueta/Valor + su propio
   botón "Agregar valor".

Si había 5 valores cargados, la pantalla tenía 6 botones que decían
"Guardar" (contando "Agregar valor"), cada uno con su propio radio de
acción exacto - fácil de confundir cuál tocar.

## Qué se hizo

`Admin\SchemaSynchronizer::saveEnumValues()` nuevo: guarda en un solo
golpe TODAS las etiquetas editadas de las filas ya cargadas, más
(opcionalmente) un valor nuevo, todo en una sola llamada. Valida TODO
antes de escribir nada — si cualquier etiqueta queda vacía, o el valor
nuevo es inválido/duplicado, no se escribe absolutamente nada, ni
siquiera las etiquetas que sí estaban bien — y solo escribe las
etiquetas que realmente CAMBIARON respecto a lo que ya había (mismo
criterio de "diff real" que ya usa `Http\EntityFormFields::onlyActualChanges()`),
para no pisar `modified_at` de una fila que el administrador ni tocó.
Internamente reusa `addEnumValue()` para el INSERT del valor nuevo (mismo
cálculo de `sort_order`, misma invalidación de caché) en vez de
duplicarlo.

`renameEnumValueLabel()` (el método viejo, un-valor-a-la-vez) NO se
borró: sigue siendo una API válida de `SchemaSynchronizer` y la sigue
ejercitando `FieldEnumValueTest`, solo que la UI ya no la llama
directamente.

`Http\Controller\SchemaFieldEnumValuesPageController::__invoke()`: el
POST pasó de "agregar un valor" a "guardar todo" — recibe
`labels[<valueId>]` (un input por fila ya cargada, sin form propio) más
`value`/`label` (el renglón "Agregar valor", ahora opcional: dejarlo
vacío significa "no estoy agregando nada, solo guardando etiquetas"). Si
`saveEnumValues()` rechaza el submit, la pantalla se vuelve a renderizar
con lo que el administrador tenía TIPEADO en ese momento (no lo que ya
había en la base), para que un error no le borre la edición a mitad de
camino.

`Http\Controller\SchemaFieldEnumValueEditController` (el controlador
viejo de "editar una fila") se **borró** — ya no lo llama nada, y este
proyecto no deja controladores muertos colgando (también se sacó su
registro en `services.yaml`).

**El problema de HTML que esto obliga a resolver**: "Borrar" (por fila)
tiene que seguir siendo su propio botón/controlador
(`SchemaFieldEnumValueDeleteController`, sin cambios), pero HTML no
permite un `<form>` anidado dentro de otro `<form>` — y ahora TODA la
tabla de valores vive dentro del único `<form>` de "Guardar". La
solución es el mismo patrón que ya usan las acciones masivas del
listado genérico (B031/B033): el botón "Borrar" de cada fila lleva su
propio `formaction` (apuntando al controlador de borrado) y su propio
`name="_csrf_token" value="..."` (en vez de un `<input type="hidden">`
compartido) — al hacer click, ESE botón manda su propio par
name/value y el navegador postea al `formaction` del botón, no a la
acción por default del `<form>`. También lleva `formnovalidate`, para
que "Borrar" una fila no dispare la validación HTML5 `required` de las
etiquetas de las OTRAS filas.

Otro detalle de UX chico: cada `<input>` de etiqueta (las ya cargadas y
las de "Agregar valor") tiene `onkeydown="return event.key !== 'Enter';"`
— sin esto, presionar Enter mientras se edita una etiqueta dispararía la
sumisión implícita del formulario usando el PRIMER botón `submit` en
orden del DOM, que resulta ser el "Borrar" de la primera fila (no lo que
el administrador querría).

La pantalla queda así, calcada del boceto de Cristian:

- Card "Origen de las opciones" - sin cambios, su propio `<select>` +
  "Guardar".
- Card "Valores" - un solo `<form>`: tabla de valores cargados (etiqueta
  editable + "Borrar" por fila) + el renglón "Agregar valor" + UN
  "Guardar" al pie de todo.

## Qué NO se tocó

- **"Origen de las opciones"** - sigue siendo su propio formulario,
  Cristian no pidió tocarlo.
- **"Borrar"** - mismo controlador, misma confirmación de JS, mismo
  criterio de borrado lógico (regla 9) - solo cambió CÓMO llega su POST
  (formaction en vez de `<form>` propio), nunca lo que hace.
- **Ningún cambio de esquema** - esto es puramente UX/arquitectura de la
  pantalla, no hay columna nueva ni migración.
- El campo deprecated sigue de solo lectura, sin ningún formulario -
  mismo criterio que antes, solo que ahora es una decisión a nivel de
  card completa en vez de por-fila.

## Tests nuevos

`backend/tests/Integration/FieldEnumValueTest.php` -
`SchemaSynchronizer::saveEnumValues()`:

- Actualiza varias etiquetas en una sola llamada.
- Guarda etiquetas Y agrega un valor nuevo en la misma llamada.
- Una etiqueta enviada IGUAL a la que ya tenía no dispara ningún UPDATE
  (se verifica que `modified_at` no cambia).
- Una etiqueta vacía entre varias rechaza TODO el lote, sin escribir
  ni siquiera las etiquetas válidas.
- Un valor nuevo duplicado rechaza el lote completo, sin tocar las
  etiquetas editadas.
- Un id de valor que pertenece a OTRO campo se rechaza.
- Un campo deprecated rechaza el guardado completo.

Verificado con `php -l` (los tres PHP tocados) y un barrido manual de
llaves `{% %}`/`{% end %}` sobre el Twig tocado (balanceado). Barrido
Regla 14 sobre todos los archivos de esta ronda: limpio.

## Qué falta para probarlo

No requiere ninguna migración - esto es solo código de aplicación. Falta
que confirmes en el navegador:

- Editar varias etiquetas de un campo Lista con valores cargados
  (incluido un carácter especial como un emoji) y tocar SOLO el botón
  "Guardar" del pie de la card "Valores" - las etiquetas deben quedar
  guardadas.
- Con el mismo click, agregar un valor nuevo completando "Etiqueta" y
  "Valor" en el renglón de abajo.
- Dejar una etiqueta vacía y tocar "Guardar" - debe rechazar el submit
  SIN perder lo que tenías tipeado en las demás filas.
- "Borrar" un valor sigue funcionando (con su confirmación) sin verse
  afectado por el resto del formulario.
- "Origen de las opciones" sigue guardando de forma independiente.
