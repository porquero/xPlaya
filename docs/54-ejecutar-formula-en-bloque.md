# 54 · Acciones masivas: "Ejecutar fórmula" (B033)

## Pedido de Cristian (verbatim, en vivo)

> Bien, ahora agrega al listado de acciones masivas, en
> bulk-selected-count, la opción para ejecutar la fórmula de la entidad
> en los registros seleccionados

Segunda acción del menú "Acción masiva" que B031 (docs/52) dejó armado
para crecer - la primera fue "Eliminar seleccionados".

## Qué se hizo

`EntityBulkRunFormulaPageController` nuevo (`POST /entities/{type}/bulk-run-formula`),
calcado de `EntityBulkDeletePageController`: recorre los ids
seleccionados uno por uno, atrapa el fallo de cada uno por separado y
sigue con el resto del lote. La diferencia está en QUÉ hace por cada id -
en vez de `DataAccess::delete()`, llama a:

```php
$this->dataAccess->update($type, $id, [], $actor);
```

Con `$changes` **vacío a propósito**. `RowMapper::toColumns()` con un
payload vacío no itera nada — no cambia ningún campo de negocio — pero
`DataAccess::applyComputedFields()` (B032, `EntityMeta::$formula`) sigue
corriendo igual, con la fila COMPLETA ya existente como contexto. En la
práctica: recalcula los campos que la fórmula de la entidad deriva, sin
tocar nada más. Es la misma idea de fondo que B031 - reusar la escritura
ya existente y ya permission-checked (`update()`, con la misma resolución
de permiso own/team fila por fila) en vez de inventar un camino de
escritura nuevo. Un id fuera de alcance de este actor, ya borrado,
inexistente, o cuya fórmula falla al evaluar para esa fila puntual
(`FormulaException` también extiende `AccessException` - ver su propio
docblock) cuenta como fallo sin frenar el resto del lote.

`EntityListPageController::canRunFormula` gatea la opción: **no** es un
método nuevo en `DataAccess` - combina dos cosas que el controller ya
sabía, `$meta->formula !== null` (la entidad tiene algo que ejecutar) y
`canEditAny()` (ya existía desde B003, mismo criterio que gatea
"Eliminar" desde B031). Sin fórmula configurada, o sin acceso de edición
a la entidad, la opción ni se ofrece.

### La pantalla: un solo `<form>`, dos endpoints posibles

Hasta esta ronda el `<form>` de acciones masivas posteaba a un único
destino (`bulk-delete`) con su `_csrf_token` en un hidden compartido.
Con una segunda acción con su propio endpoint y su propio token CSRF, eso
ya no alcanza - la solución no fue duplicar las casillas en dos
`<form>` (HTML no deja que un mismo grupo de inputs pertenezca a dos
formularios a la vez), sino que cada botón de acción trae su propio
`formaction` (atributo HTML5 que sobrescribe el `action` del `<form>`
solo para ESE submit) y su propio `_csrf_token` como `name`/`value` del
propio `<button>`, no como hidden aparte:

```html
<button type="submit" formaction="{{ path('xplaya_entity_bulk_run_formula', ...) }}"
        name="_csrf_token" value="{{ csrf_token('xplaya_entity_bulk_run_formula') }}">
```

Cuando se hace click en un `<button type="submit">`, el navegador manda
el `name`/`value` de ESE botón nada más - los otros botones submit del
mismo formulario no aportan nada a la petición. Así, el token que llega
al servidor es siempre el del endpoint que realmente se está invocando,
sin que un hidden compartido pueda quedar desincronizado ni que haga
falta duplicar el par de casillas. El `action` del propio `<form>` queda
en el primer endpoint disponible (delete si el actor puede borrar, si no
run-formula) solo como valor por default inerte - nunca se dispara sin
que se haga click en alguno de los botones, porque no hay ningún otro
control (texto, etc.) que dispare un submit implícito con Enter.

El resto del mecanismo de B031 no cambió: las casillas siguen scoped a la
página/búsqueda visible, la barra sigue oculta hasta tildar 1+, y
`limit`/`offset`/`q` siguen viajando como hidden para volver a la misma
vista al terminar.

## Seguimiento: el aviso de error incluye el motivo real

Cristian ejecutó la acción con una fórmula rota (`related('cliente').name`
- `.propiedad` sobre el arreglo que devuelve `related()`) y el aviso solo
decía "1 registro no se pudo procesar (sin permiso de edición sobre esa
fila, ya no existe, o la fórmula falló...)": el `catch (AccessException)`
descartaba el mensaje y no quedaba nada en ningún log. Ahora el
controller guarda `$e->getMessage()` por cada fallo, los agrupa por motivo
(una fórmula rota falla igual en todas las filas) y el aviso lista hasta 3
motivos distintos con su cantidad de registros, más "y N motivos más" si
hay otros. El texto es el mismo que ya muestra el formulario de edición
inline, y Twig lo escapa. No se agregó logger: el controller no tiene uno
inyectado y Monolog no está instalado.

## Qué NO se tocó (fuera de alcance)

- Sigue sin existir "aplicar a todo lo que matchea la búsqueda en todas
  las páginas" - herencia de B031, aplica igual acá.
- No hay una vista previa de qué va a cambiar antes de ejecutar - corre
  directo, como "Eliminar seleccionados".

## Tests nuevos

`backend/tests/Integration/SchemaSynchronizerTest.php`:
- `test_an_empty_update_recomputes_a_formula_added_after_the_record_existed`:
  el caso real que motiva esto - una fórmula que se configura DESPUÉS de
  que el registro ya existía no lo toca sola; recién se aplica cuando
  alguien llama `update()` sobre esa fila, aunque sea sin cambiar nada
  más.
- `test_running_a_formula_on_multiple_ids_continues_past_a_denied_one`:
  mismo criterio de lote que ya prueba el borrado masivo (B031) - un id
  alcanzable se actualiza, otro fuera de alcance no, sin que uno frene al
  otro.

## Qué falta para probarlo

- `phpunit`/`deptrac` reales (no corren en este entorno).
- Confirmar en el navegador: con una fórmula configurada, tildar
  registros y elegir "Ejecutar fórmula" recalcula los campos derivados de
  cada uno; sin fórmula configurada, la opción no aparece en el
  dropdown; un rol sin permiso de edición no ve ni la casilla.
