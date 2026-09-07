# 24 — Diagrama en "Nueva relación"

Pedido de Cristian: reestructurar `admin/schema/relation_new.html.twig`
(docs/20) para que se pueda intuir de un vistazo qué relación se está
declarando — un ícono que represente el tipo de relación al elegirla, y
columnas para leer "entidad A > tipo de relación < entidad B". Sin nada
elaborado gráficamente, y sacando el texto de ayuda/hint que tenía el
formulario.

Cambio puramente de presentación: ni el controlador
(`SchemaAddRelationPageController`) ni `SchemaSynchronizer::createRelation()`
se tocaron — los mismos cinco campos (`direction`, `otherEntity`,
`belongsToName`, `hasManyName`, `fkColumn`), la misma validación, el mismo
POST.

## Qué cambió

Los dos primeros campos (`direction`, `otherEntity`) — antes dos
`<select>` uno debajo del otro, cada uno con su propio texto de ayuda —
ahora comparten una fila de tres columnas:

- **Izquierda**: la entidad desde la que se abrió el formulario
  (`{{ entity }}`), fija, en una caja con borde.
- **Centro**: dos chevrones apuntando hacia adentro, un ícono entre
  medio que cambia según el tipo elegido, y debajo el mismo `<select
  name="direction">` de siempre.
- **Derecha**: el mismo `<select name="otherEntity">` de siempre, pero
  con el aspecto de una caja como la de la izquierda — para que se lea
  como "la otra entidad de la relación", no como un campo de formulario
  suelto.

El ícono central (`#relation-type-icon`) lo cambia un bloque nuevo en
`app.js` (mismo patrón de "un solo entrypoint" que ya usan el toggle de
tema y el picker de relaciones, docs/21): `ti-help-circle` mientras no se
eligió nada, `ti-arrows-join` para "Muchos a uno" (converge — el lado
"muchos" es el actual), `ti-arrows-split` para "Uno a muchos" (se abre —
el actual es el lado "uno"). Es puramente informativo: no reordena ni
oculta ningún campo, solo refleja la selección ya hecha en el `<select>`
real.

Se sacaron las cuatro `<small class="form-hint">` que tenía el formulario
(la de tipo de relación, y las de `belongsToName`/`hasManyName`/`fkColumn`)
— las etiquetas de cada campo (`<label>`, no hint) siguen exactamente
igual, incluyendo "lado 'muchos'"/"lado 'uno'" en los nombres de la
relación, que ya decían por sí solas a qué lado corresponde cada una sin
necesitar una explicación aparte.

## Verificación

1. Abrir `/admin/schema/entities/{cualquierEntidad}/relations/new`: debe
   verse la fila de tres columnas con la entidad actual a la izquierda,
   el ícono neutro al centro y el selector de la otra entidad a la
   derecha.
2. Elegir "Muchos a uno": el ícono central cambia a las flechas
   convergentes. Elegir "Uno a muchos": cambia a las flechas que se
   abren. Volver a "—": vuelve al ícono neutro.
3. Confirmar que ya no aparece ningún texto de ayuda bajo los campos.
4. Enviar el formulario completo y confirmar que la relación se crea
   igual que antes (docs/20 §7) — este capítulo no cambió nada del lado
   del servidor.

## Corrección: etiquetas y resumen en vivo (caso Hijo/Padre)

Reporte de Cristian tras usar el formulario de arriba: configuró una
relación "Hijo pertenece a Padre" así — desde la página de `Hijo`, tipo
"Muchos a uno" (correcto, `Hijo` es el lado "muchos"), entidad
relacionada `Padre`, `belongsToName = hijos`, `hasManyName = papa`,
`fkColumn = papa_id`. El resultado (`Hijo.hijos → BelongsTo → Padre`,
campo `hijosId`/`papa_id`; `Padre.papa → HasMany → Hijo`) le pareció
ilógico.

Se verificó primero que **no hay bug en el motor**: dados esos inputs
literales, `SchemaSynchronizer::createRelation()` y
`CompositeEntityMetaProvider::all()` produjeron exactamente lo que
docs/20 §4 documenta. El problema real es que `belongsToName` y
`hasManyName` invitan a escribir el nombre al revés de lo que
corresponde:

- `belongsToName` **vive físicamente** en el lado "muchos" (por eso su
  etiqueta decía "lado 'muchos'"), pero **debe nombrar** el lado "uno"
  al que apunta — el campo que crea es `{nombre}Id`, así que el nombre
  correcto es el de la entidad singular destino (`papa`, no `hijos`).
- `hasManyName` vive en el lado "uno" (etiqueta "lado 'uno'"), pero
  **debe nombrar** la colección del lado "muchos" (`hijos`, no `papa`).

Ese cruce ubicación-vs-significado es justo lo que llevó a cargar los
dos campos invertidos — y lo agravé al sacar en la sección anterior el
hint que explicaba "el campo que se crea se llama `{nombre}Id`". En vez
de reponer un hint estático, se reemplazó por retroalimentación viva,
calculada con los nombres reales de entidad en juego:

- Las etiquetas de `belongsToName`/`hasManyName` ahora llevan dos
  `<strong>` (`#relation-belongsToName-owner`/`-target`,
  `#relation-hasManyName-owner`/`-target`) que `app.js` completa en cada
  cambio de `direction`/`otherEntity`, con el nombre real de "en qué
  entidad vive el campo" y "a qué entidad nombra/agrupa".
- Debajo de `fkColumn` se agregó `#relation-preview`, una oración en
  lenguaje llano que se recalcula con cada tecla: "**{many}** tendrá un
  campo `{belongsToName}Id` (columna `{fkColumn}`) que apunta a
  **{one}**. Desde **{one}** vas a poder listar sus `{hasManyName}`
  (los {many} relacionados)." — antes de enviar el formulario, se puede
  leer exactamente qué va a pasar.
- Los `placeholder` de ambos campos se corrigieron a ejemplos
  consistentes con el caso real (`papa` / `hijos`, en vez de
  `account` / `contacts`, que no dejaban ver el cruce).

Sigue sin tocarse nada del controlador ni de `SchemaSynchronizer` — es
el mismo POST, misma validación; solo cambió qué tan fácil es cargar los
dos nombres al revés.

### La relación Hijo/Padre ya creada

Como docs/20 §5 ya dejaba anotado, todavía no existe edición ni borrado
de relaciones por UI — igual que pasó con la entidad `pqr` (docs/22), la
corrección de una relación ya creada con nombres invertidos es manual.
Para el caso concreto de Cristian, no hace falta tocar la columna física
(`papa_id` ya está bien puesta en `Hijo` apuntando a `Padre`) — solo hay
que corregir los nombres lógicos:

```sql
UPDATE xplaya_relation_definition
   SET belongs_to_name = 'papa',
       has_many_name   = 'hijos'
 WHERE many_entity = 'Hijo'
   AND one_entity  = 'Padre';

UPDATE xplaya_field_definition
   SET logical_name = 'papaId'
 WHERE column_name = 'papa_id'
   AND entity_definition_id = (
       SELECT id FROM xplaya_entity_definition WHERE name = 'Hijo'
   );
```

Verificación: no hay caché de por medio — `DbEntityMetaProvider` lee
`field_definition`/`relation_definition` directo en cada request (la misma
razón por la que `provisionField()` se puede llamar en el mismo request que
lo creó, ver docs/23), así que el UPDATE se refleja de inmediato: recargar
la vista de detalle de `Hijo` y de `Padre` alcanza para ver los nombres
corregidos, sin reiniciar nada.
