# 26 — Confirmar/Cancelar en el picker single, y "Solo disponibles" en el multi

Pedido de Cristian, en el mismo hilo que docs/25:

- **Modo single** (BelongsTo, p. ej. "PadreId"): agregar los botones
  "Cancelar"/"Relacionar" en vez de aplicar y cerrar apenas se hace clic
  en un resultado.
- **Modo multi** ("Seleccionar registros relacionados"): agregar un
  switch true/false, activado por defecto, que muestre "sin asociados" —
  para no reasignar sin querer un registro que ya pertenece a otra
  entidad. El nombre del label quedó a mi criterio: **"Solo
  disponibles"**.

## Modo single: confirmar en vez de aplicar al toque

Antes, `renderResults()` aplicaba el valor y cerraba el modal en el mismo
click (`setSingleValue()` + `closeModal()`). Ahora:

- El click en un resultado sólo lo marca como selección pendiente: la fila
  queda resaltada (`.active`) y el botón `.relation-picker-confirm` del
  nuevo `modal-footer` (agregado en `_form_fields.html.twig`) se habilita,
  guardando `{id, label}` en su propio `dataset` (no hace falta una
  variable compartida — vive en el DOM del botón, así que sobrevive a que
  se vuelva a buscar y se rearme la lista de resultados).
- "Relacionar" (antes deshabilitado) aplica lo pendiente
  (`setSingleValue()`) y recién ahí cierra el modal.
- "Cancelar" (`data-bs-dismiss="modal"`, sin JS propio) cierra sin aplicar
  nada.
- Al reabrir el modal (`shown.bs.modal`), se limpia la selección pendiente
  y se vuelve a deshabilitar "Relacionar" — mismo criterio que ya se usaba
  para reiniciar el término de búsqueda.

El modo multi no cambió en este punto: seguía sin cerrarse solo (docs/25
ya lo había confirmado revisando el código), así que no había nada que
arreglar ahí.

## Modo multi: "Solo disponibles"

Docs/25 ya excluía del picker lo que apunta al registro desde el que se
abrió el modal (no reofrecer lo que la tabla de arriba ya lista). Pero un
Hijo sólo puede tener un Padre a la vez (una sola columna FK) — si ya
pertenece a OTRO Padre y se lo "adjunta" acá, `EntityRelationAttachController`
simplemente reescribe esa columna, quitándoselo a su padre anterior sin
avisar. Cristian pidió una salvaguarda por defecto contra eso.

- **`DataAccess::searchLabel()`** suma `bool $onlyUnassignedTo = false`.
  Cuando es `true` (y hay `$excludeRelatedToType`), la condición pasa de
  "no apunta a ESTE id" (docs/25) a "la columna está vacía" —
  `onlyUnassignedTo()`, nuevo método privado, hermano de
  `excludingAlreadyRelated()`, ambos factorizados sobre un
  `combineScope()` común que arma el AND entre el scope existente y la
  condición nueva. Con `onlyUnassignedTo=true` el filtro de docs/25 queda
  subsumido (vacío implica "no es este"), así que no hace falta aplicar
  los dos a la vez.
- **`EntityPickerSearchController`** lee `onlyUnassigned` de la query
  string (`getBoolean`, default `false`) y lo pasa tal cual.
- **`entity/detail.html.twig`**: el modal multi suma un
  `form-check form-switch` — `.relation-picker-only-unassigned`,
  `checked` por defecto — con la etiqueta "Solo disponibles".
- **`app.js`**: `runSearch()` relee el estado del switch en cada búsqueda
  (no se guarda en una variable — el usuario lo puede destildar sin cerrar
  el modal) y agrega `onlyUnassigned=1|0` a la URL; un listener de
  `change` en el switch dispara una búsqueda nueva al tocarlo.

El picker single no manda nada de esto — ahí "ya asignado a otra entidad"
no es un concepto que aplique.

## Verificación

1. Test de integración nuevo:
   `test_search_label_only_unassigned_excludes_records_already_pointing_at_any_source`
   — dos Padre, tres Hijo (uno de cada Padre, uno sin padre); pide
   `searchLabel('Hijo', '', $actor, 20, 'Padre', $padre1,
   onlyUnassignedTo: true)` y confirma que sólo el Hijo sin padre queda en
   el resultado (ni el de Padre Uno ni el de Padre Dos).
2. Manual, modo single: abrir el picker de un campo BelongsTo, elegir un
   resultado — debe resaltarse y habilitar "Relacionar", sin cerrar el
   modal todavía; "Cancelar" debe cerrar sin cambiar el campo;
   "Relacionar" debe aplicar la selección y cerrar.
3. Manual, modo multi: abrir "Seleccionar registros relacionados" con
   "Solo disponibles" tildado (por defecto) — sólo deben listarse los
   registros sin ningún padre asignado. Destildarlo debe volver a mostrar
   los que pertenecen a otros padres (pero seguir excluyendo los que ya
   son de este, por docs/25).

## Corrección: "Relacionar" no cerraba el modal

Cristian probó el flujo y encontró que "Cancelar" cerraba el modal pero
"Relacionar" no — el atributo `data-pending-id`/`data-pending-label` sí
quedaba escrito en el botón (confirmado con las devtools: la selección se
aplicaba), pero `closeModal()` (`window.bootstrap.Modal
.getOrCreateInstance(modalEl).hide()`, llamado a mano desde el propio click
handler de "Relacionar") no cerraba el modal de forma confiable — el único
rastro era un warning de Bootstrap sobre `aria-hidden`/foco en la consola,
sin error real.

Cristian probó agregarle `data-bs-dismiss="modal"` al botón "Relacionar" —
el mismo mecanismo declarativo que ya usa "Cancelar" — y confirmó que así
sí cierra siempre. Se adoptó esa solución: se sacó la llamada a
`closeModal()` del listener de "Relacionar" (que ahora sólo aplica la
selección pendiente) y se agregó `data-bs-dismiss="modal"` al botón en
`_form_fields.html.twig`. El propio listener sigue corriendo primero
(está pegado directo al botón, fase de target) y el data-api de Bootstrap
recién cierra después (fase de bubbling hacia `document`), así que el
orden queda igual que antes: se aplica y DESPUÉS se cierra. La función
`closeModal()` quedó sin ningún llamador y se sacó del archivo.

## Pendiente: "Solo disponibles" también en modo single

Cristian pidió llevar el mismo switch "Solo disponibles" al picker single
(BelongsTo). Sin resolver todavía porque el mecanismo de docs/26 no se
puede reusar tal cual: `onlyUnassignedTo()` funciona mirando la columna
FK **de la entidad que se está buscando** (`{fkColumn} IS NULL`) - eso
tiene sentido en el modo multi porque ahí se busca sobre el lado "muchos"
(el que TIENE la columna FK). En el modo single (p. ej. elegir el Padre
para un Hijo vía `papaId`) se busca sobre el lado "uno" (`Padre`), que NO
tiene ninguna columna FK propia para esta relación — la tiene `Hijo`. Un
Padre puede tener válidamente muchos Hijos a la vez (HasMany), así que "ya
tiene un Hijo asignado" no es un motivo para excluirlo por defecto como sí
lo es "esta columna ya apunta a otro lado" en el modo multi; aplicar
`onlyUnassignedTo()` tal cual al modo single, o no haría nada (si no hay
relación BelongsTo de vuelta, se degrada a sin filtrar - un toggle inerte)
o, si se lo forzara a mirar la relación incorrecta, ocultaría Padres
perfectamente válidos.

Antes de tocar código hace falta que Cristian precise qué debería filtrar
"Solo disponibles" en modo single - la lectura más probable es "ocultar
los Padre que ya tienen al menos un Hijo" (una relación de facto uno a uno
aunque el esquema sea HasMany), pero eso necesita una subconsulta
`EXISTS` contra la tabla de Hijo, no el mismo chequeo `IS NULL` de
docs/26 - un mecanismo distinto, no una reutilización directa.

## "Solo disponibles" en modo single: no era eso

La respuesta de Cristian a la pregunta de arriba: no se refería a "el
Padre ya tiene otro Hijo" — el problema concreto era que, al editar un
Hijo que YA tiene un Padre asignado y abrir el picker para buscar otro,
el Padre actual volvía a aparecer en la lista de resultados, lo cual
confundía ("¿por qué me lo vuelve a mostrar si ya lo tiene?").

Esto no necesita ningún mecanismo de servidor ni un switch — es un filtro
puramente del lado del cliente sobre la selección ya hecha en ESTE campo,
no sobre una relación entre entidades. `renderResults()` ahora, en modo
single, lee el valor actual del input oculto del campo
(`document.getElementById(singleFor).value` — el mismo que muestra el
input de sólo lectura de al lado, y que ya refleja lo último confirmado
si el modal se reabrió sin guardar el formulario) y saca ese id de la
lista antes de renderizarla. A diferencia de "Solo disponibles" (modo
multi), no hace falta un toggle: nunca hay un motivo legítimo para volver
a ofrecer, dentro de una búsqueda de "otro valor", el que ya está puesto.

Con esto, los dos pedidos de Cristian sobre el modo single quedan
resueltos: confirmar con "Relacionar"/"Cancelar" (con el cierre corregido
vía `data-bs-dismiss`) y no volver a listar la selección actual.
