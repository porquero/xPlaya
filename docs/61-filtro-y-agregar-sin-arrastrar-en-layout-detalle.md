# 61 · Filtro y "agregar sin arrastrar" en el editor de Layout de Detalle

Pedido de Cristian, verbatim: "Agrega un filtro, o una solución
funcional, de campos en la configuración del layout/detail ya que cuando
son muchos no se alcanzan a arrastrar hasta arriba los que están más
abajo".

## El problema

`entity_layout_detail.html.twig` (editor visual del Layout de Detalle,
GridStack sobre una grilla de 12 columnas, docs/19) muestra dos columnas
lado a lado: "Campos disponibles" (una lista para arrastrar) a la
izquierda, la grilla de destino a la derecha. La lista de disponibles no
tenía ningún techo de altura propio (`app.css`, `.layout-available-field`
solo fijaba `cursor: grab`) - crecía junto con la página entera. En una
entidad con muchos campos personalizados, un campo cerca del final de esa
lista podía quedar bien por debajo del alto de pantalla, mientras la
grilla de destino sigue estando arriba de todo. GridStack (`dd-gridstack`,
sin jQuery UI) no hace auto-scroll de la página mientras se arrastra, así
que ese campo quedaba, en la práctica, imposible de arrastrar hasta la
grilla sin soltar el mouse, hacer scroll manual, y reintentar - a veces
ni así.

## La solución: tres cambios que se complementan, ninguno reemplaza a los otros

**1. Filtro de texto** (`layout-available-fields-filter`, input arriba de
la lista, oculto si la entidad no tiene ningún campo disponible) - filtra
en vivo por etiqueta O por nombre lógico, insensible a mayúsculas/tildes
(mismo `normalize('NFD')` que ya usa el autocompletado de
`field_new.html.twig`, pero sin compartir código con él a propósito - ver
más abajo). Acorta la lista visible sin tocar la grilla ni el estado de
GridStack, así que el campo buscado queda a mano sin necesidad de
scroll.

**2. Botón "+" por campo, sin arrastrar** (`layout-available-field-add`) -
agrega el campo directo a la grilla como una fila nueva de ancho 6 al
final (`x: 0, y: grid.getRow()`, mismo mecanismo que ya usa "Agregar
separador"), sin ningún arrastre de por medio. El usuario después lo
reposiciona/redimensiona arrastrando DENTRO de la grilla - un trayecto
corto, siempre visible, que nunca tiene el problema original. Esto
resuelve el caso de raíz, con o sin filtro: ningún campo queda
"inalcanzable" por estar lejos en la lista.

**3. Techo de altura con scroll propio** (`#layout-available-fields {
max-height: 480px; overflow-y: auto; }`, `app.css`) - la lista deja de
crecer con la página entera; con muchos campos, scrollea sola dentro de
su propio card. Complementa a los dos anteriores: aunque alguien elija
seguir arrastrando en vez de usar "+", la lista ahora se mantiene acotada
en vez de estirar la página al infinito.

## Detalles de implementación

`placeAvailableField(fieldName, fieldLabel, position)` (`app.js`) es la
función compartida entre el drop de GridStack (`grid.on('dropped', ...)`)
y el click del botón "+" - agrega el widget a la grilla y saca la fila de
"disponibles"; antes esa lógica solo vivía duplicada dentro del handler
de `dropped`.

El markup que arma `entity_layout_detail.html.twig` para cada fila
inicial de "disponibles" (ícono de arrastre + etiqueta + código + botón
"+") tiene que coincidir exactamente con el que arma `app.js` cuando un
campo VUELVE a esa lista al sacarlo de la grilla (el handler de "Quitar")
- si difieren, un campo restaurado pierde el botón "+" hasta recargar la
página. Se ajustó ese segundo lugar para que arme el mismo HTML.

Un campo restaurado a "disponibles" mientras el filtro tiene texto
tipeado respeta ese filtro (`matchesAvailableFieldsFilter()`, compartida
también con el listener del input) - si no matchea, vuelve oculto en vez
de reaparecer igual.

Sin `stripAccents`/`normalize()` compartido con el autocompletado de
"Nombre lógico"/"Columna física" de `field_new.html.twig` a propósito -
ese vive en su propio closure de `DOMContentLoaded`, sin nada exportado -
mismo criterio de duplicación que ya rige entre
`EntityCreatePageController`/`EntityEditPageController` en el lado PHP.
Dentro del closure del editor de Layout de Detalle sí hay una única
`normalize()`/`matchesAvailableFieldsFilter()` compartida entre el filtro
y el campo restaurado, porque ahí es la MISMA función, no una duplicada.

## Deliberadamente fuera de esta versión

- Ningún auto-scroll de la página durante un arrastre activo (posible con
  una librería de drag&drop más completa, pero se optó por evitar el
  arrastre largo en primer lugar con el botón "+", más simple y sin
  dependencias nuevas).
- El mismo filtro NO se agregó a `entity_layout_list.html.twig` (B040,
  docs/56) - esa pantalla ya resolvió este mismo problema de raíz, antes,
  eligiendo botones subir/bajar en vez de arrastre; no tiene una lista de
  "disponibles" larga de la que arrastrar algo lejos.
- Ningún cambio de servidor: `SchemaEntityLayoutDetailPageController`,
  `SchemaEntityLayoutDetailSaveController` y `Access\Meta\DetailLayout`
  quedan intactos - todo esto es presentación en el cliente, el árbol
  guardado no cambia de forma.

## Ajuste pedido tras probarlo: ancho estándar, sin scroll horizontal

Cristian, verbatim: "en la columna de 'Campos disponibles' o el id
layout-available-fields hazlo más ancho o define un ancho estándar
independiente del largo del campo, ya que queda algo desordenado
visualmente, específicamente el botón '+', que debe seguir una misma
línea vertical. También no usar el scroll horizontal."

Causa real: `flex-fill` (la utilidad de Bootstrap que ya traía el `<span>`
de la etiqueta/código) no alcanza para achicar un item flex por debajo
del ancho de su propio contenido - un nombre de campo largo, sin espacios
donde el texto pudiera cortar, empujaba esa fila más ancha que la lista
entera, corriendo el botón "+" (que sigue siendo `flex: 0 0 auto`) un
poco más a la derecha en cada fila, según cuánto texto tuviera esa fila
en particular - de ahí lo "desordenado" y el botón sin una línea vertical
fija.

Corrección: `.layout-available-field-label` (clase nueva, reemplaza el
`flex-fill` genérico) suma `min-width: 0` - recién con eso el `<span>`
puede angostarse por debajo de su contenido, y `overflow: hidden` +
`text-overflow: ellipsis` + `white-space: nowrap` recortan el sobrante en
vez de desbordarlo. El resultado: toda fila mide EXACTAMENTE el ancho de
la lista, sin importar el largo del nombre - el "ancho estándar
independiente del largo del campo" pedido - así que el botón "+" cae
siempre en la misma columna vertical. El nombre completo (etiqueta +
nombre lógico) sigue entero en el atributo `title` de ese `<span>`
(tooltip nativo al pasar el mouse) - truncar es solo visual, nunca pierde
información.

De yapa, "hazlo más ancho": la columna de "Campos disponibles" pasa de
`col-lg-3` a `col-lg-4` (la grilla de destino cede ese espacio, de
`col-lg-9` a `col-lg-8`) - más aire antes de que la elipsis tenga que
recortar nada.

"No usar el scroll horizontal": ningún cambio agrega una barra de scroll
horizontal - al contrario, `#layout-available-fields` suma
`overflow-x: hidden` explícito, a propósito, como cinturón de seguridad
además de la corrección de arriba (que ya evita el desborde en el
origen).

El markup que un campo restaurado arma en `app.js` al sacarlo de la
grilla ("Quitar") se actualizó para usar la misma clase
`layout-available-field-label` (con su propio `title`) - mismo criterio
que ya se aplicó en el primer alcance de este mismo doc: si el markup
generado en el cliente difiere del que arma el servidor, un campo
restaurado vuelve a romper la alineación hasta recargar la página.

## Falta para probarlo

- `node --check` sobre `app.js` (sin suite de tests para JS en este
  proyecto) - sin errores de sintaxis.
- En el navegador, con una entidad de muchos campos personalizados: (1)
  escribir en el filtro y confirmar que la lista se acorta por etiqueta y
  por nombre lógico; (2) usar el botón "+" de un campo y confirmar que
  aparece como fila nueva al final de la grilla, sin arrastrar nada; (3)
  sacar ese campo de la grilla con "Quitar" y confirmar que vuelve a
  "disponibles" con su botón "+" intacto; (4) con el filtro con texto
  tipeado, sacar un campo de la grilla que NO matchee el filtro y
  confirmar que vuelve oculto, no visible; (5) confirmar que la lista de
  "disponibles" ya no estira la página entera, sino que scrollea dentro
  de su propio card. (6) con campos de nombre bien largo y bien corto
  mezclados, confirmar que el botón "+" queda siempre en la misma
  columna vertical y que el texto largo se recorta con "..." (el nombre
  completo aparece en el tooltip al pasar el mouse), sin que aparezca
  ninguna barra de scroll horizontal.
