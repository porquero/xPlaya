# 25 — El picker de "Seleccionar registros relacionados" excluye lo ya relacionado

Reporte de Cristian: el botón `#attach-modal-XXX` de una relación HasMany
(docs/21) sólo mostraba los registros que ya estaban relacionados — su uso
es justo el contrario, listar los que NO están relacionados todavía para
poder elegirlos.

## Causa

`EntityPickerSearchController` (GET `/entities/{type}/picker?q=...`) es un
único endpoint compartido por dos modos de picker (docs/21): selección
única para un campo BelongsTo, y selección múltiple para el panel de
relacionados. Hace un `DataAccess::searchLabel($type, $term, $actor,
$limit)` completamente genérico — sin ningún parámetro que le diga "esta
búsqueda es para adjuntar A la relación X de tal registro". No hay bug de
permisos ni de ACL: el picker simplemente no tenía forma de saber que
debía excluir nada.

Para una relación HasMany sin junction (lo único que
`EntityRelationAttachController` sabe adjuntar — ver su propio docblock),
"ya relacionado" significa: el campo FK del registro objetivo ya apunta al
registro desde el que se abrió el modal. Adjuntar es literalmente editar
ese campo (`DataAccess::update($relation->targetEntity, $targetId,
[$fkField => $id], $actor)`), así que excluir "lo ya relacionado" es
excluir las filas donde esa columna física ya vale el id actual.

## Qué cambió

- **`DataAccessInterface::searchLabel()`** suma dos parámetros opcionales
  al final, `$excludeRelatedToType`/`$excludeRelatedToId`. Cuando ambos
  vienen, se arma una condición extra —
  `({columna FK} IS NULL OR {columna FK} != :pickerExcludeId)` — y se ANDea
  sobre el mismo `QueryFragment` de scope que ya usa el resto del método
  (`ScopePredicate::$where`), antes de pasarlo a `fetchRows()`/
  `searchRows()`. La columna FK se resuelve con `fkColumnFor()`, el mismo
  método privado que ya usaba `relate()` — mismo lookup, ningún concepto
  nuevo.
- Si `$entityType` no tiene ninguna relación BelongsTo de vuelta hacia
  `$excludeRelatedToType` (petición vieja o mal armada), `fkColumnFor()`
  tira `\LogicException` y `searchLabel()` la atrapa y se degrada a una
  búsqueda sin filtrar — nunca un 500, mismo criterio que ya aplicaba a
  "sin campo etiqueta legible" o "sin término todavía".
- **`EntityPickerSearchController`** lee `excludeRelatedToType`/
  `excludeRelatedToId` de la query string (ausentes → `null`, ausentes →
  comportamiento idéntico al de antes) y se los pasa a `searchLabel()`.
- **`entity/detail.html.twig`**: el input de búsqueda del `attach-modal`
  (modo multi, el único que necesita esto) ahora lleva
  `data-exclude-related-to-type="{{ type }}"` y
  `data-exclude-related-to-id="{{ id }}"` — la entidad/id desde la que se
  abrió el modal. El picker de selección única (`_form_fields.html.twig`)
  no se tocó: ahí "ya relacionado" no es un concepto, cualquier registro
  del tipo destino es una opción válida.
- **`app.js`** (`runSearch()`) agrega esos dos `data-*`, si están
  presentes, como query params de la llamada a `/entities/{type}/picker`.

## Verificación

1. Test de integración nuevo en `SchemaSynchronizerTest.php`:
   `test_search_label_excludes_records_already_pointing_at_the_given_relation_source`
   — reproduce el caso real (Hijo BelongsTo Padre vía `papaId`/`papa_id`,
   docs/24): crea dos Padre y cuatro Hijo (dos ya apuntando a Padre Uno, uno
   a Padre Dos, uno sin padre), y confirma que `searchLabel('Hijo', '',
   $actor, 20, 'Padre', $padre1)` deja afuera solo los dos que ya apuntan a
   Padre Uno.
2. `test_search_label_degrades_gracefully_when_the_exclude_relation_does_not_exist`
   — confirma que pedir la exclusión contra una entidad sin relación de
   vuelta no rompe nada, sólo ignora el filtro.
3. Manual: abrir el detalle de un registro con una relación HasMany
   (p. ej. Padre), click en "Seleccionar registros relacionados" — el
   picker ya no debe listar los Hijo que aparecen en la tabla de arriba,
   sólo los que todavía no apuntan a este Padre.

## Lo que sigue sin resolver: el cierre del modal al seleccionar

Cristian reportó, en el mismo mensaje, que tanto el picker de selección
única (BelongsTo, p. ej. "PadreId") como el de selección múltiple
("relacionado") cierran el modal apenas se elige un registro. Revisando
`app.js`: el modo single SÍ cierra el modal a propósito (un campo, un
valor — `closeModal()` explícito tras `setSingleValue()`, documentado
desde docs/21). El modo multi, en cambio, NO llama a `closeModal()` en
ningún lado del código actual — el click en un resultado sólo agrega un
chip y deshabilita ese botón, dejando el modal abierto para seguir
eligiendo, que es justo el comportamiento que se buscaba con el diseño de
"chips" (armar varias relaciones antes de un solo submit).

No se tocó nada de esto todavía porque el reporte admite más de una
lectura y no hay forma de reproducirlo desde acá (sin navegador/DB en
vivo): puede ser que el modal multi se cierre en un caso que el código no
contempla, o que la observación se refiera a lo que pasa DESPUÉS de
apretar "Relacionar" (ahí sí se recarga toda la página, porque es un POST
normal con redirect — eso no sería un bug, es cómo funciona el formulario
hoy), o que en realidad la queja sea que el picker single tampoco debería
cerrarse solo. Se le preguntó a Cristian cuál de las tres describe lo que
ve, para no tocar código a ciegas.
