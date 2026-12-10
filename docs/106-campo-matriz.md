# 106 — Campo Matriz (entrega 1)

Un tipo de campo genérico: una **lista de filas** con columnas con nombre.
Pedido de Cristian, para no crear varios campos sueltos por cada dato
asociado a un registro (por ejemplo, las acciones de una tarea con su valor
pendiente). La entrega 2 construye encima el modo «Botones de acción».

## Decisiones

- **JSON, no `serialize`.** La columna es `JSON`; el motor siempre ve un
  array PHP. `unserialize` abre la puerta a objetos arbitrarios, solo lo lee
  PHP y un cambio manual lo corrompe sin avisar. JSON lo leen las
  integraciones y se repara a mano.
- **Una columna física por campo lógico** (el invariante del motor se
  mantiene): la matriz es una sola columna `JSON`, anulable, sin `DEFAULT`.
- **Columnas con nombre**, no posiciones: cada fila es `{code, label, …}`
  y se accede por nombre. Las columnas se definen al crear el campo
  (`nombre,Etiqueta,tipo`, tipos text/number/boolean, hasta 8) y quedan
  congeladas, igual que el tipo (regla 11).
- **Validación única** en `Access\MatrixValue::normalize()`: sin columnas
  desconocidas, números como números, sí/no como booleanos, filas vacías
  descartadas, hasta 50 filas. Se aplica en `RowMapper::toColumns()`, así que
  cubre formulario, API y reglas por igual.

## Dónde está

`Access/Meta/{FieldType::Matrix,MatrixColumn,MatrixColumnType}.php`,
`FieldDefinition::$matrixColumns` (al final del constructor),
`Access/MatrixValue.php`, `Access/Exception/InvalidMatrixValueException.php`,
`SchemaSynchronizer::addField(matrixColumns:)`, `SchemaGateway`
(`matrix_columns`, `sqlTypeFor` → `JSON`), `EntityFormFields` (widget
`matrix`), `entity/_form_fields.html.twig` (editor de filas),
`entity/_matrix_table.html.twig` (vista), `backend/assets/app.js`.

En el listado y la exportación una matriz se muestra como «N filas».

## Migración

`database/migraciones/106-campo-matriz.sql` (una columna nueva en
`xplaya_field_definition`; `database/schema.sql` ya la trae).

## Entrega 2: modo «Botones de acción»

**Decisión posterior:** una matriz genérica (tabla de filas en el registro) no
resultó útil para registros de una sola ficha (p. ej. edad y sexo). Por ahora
el alta de campos solo ofrece el tipo **Botones de acción**; el motor sigue
soportando la matriz genérica (y los campos ya creados siguen editables), pero
no se ofrece al crear. Ideas futuras: widgets en detalle/formulario y grillas
de registros relacionados.

- **Columnas base obligatorias**: `code`, `label`, `selected`
  (se agregan solas, siempre primero). Las demás son opcionales y libres
  (por ejemplo `value` para un descuento pendiente de aprobar). Una columna
  extra no puede repetir una base.
- **Una fila por botón.** La fila con `selected = sí` es la respuesta;
  una vez elegida, no cambia (el resto de las celdas sí se pueden editar).
  Solo una fila puede estar elegida y los códigos no se repiten.
- **Detalle**: se dibuja un botón por fila mientras no haya respuesta
  (mismo panel que los botones de una Lista). El campo no aparece en el
  formulario del registro: lo llenan las reglas.
- **Reglas**:
  - «Ofrecer acciones»: asignar a la matriz una lista de códigos
    (`["approve","reject"]`); la etiqueta sale del código.
  - Escribir una celda: campo `matriz.código.columna`
    (`actions.approve.value`) en un `updateRecord`; solo reescribe esa
    celda y no se puede tocar `code` ni `selected`.
- Las acciones de una Lista con campo de respuesta siguen funcionando igual.

Migración: `database/migraciones/107-matriz-como-botones-de-accion.sql`.

## Fuera de esta entrega

Setup IA conoce solo el campo de botones de acción (`addField` con
`type: actions` y `extraColumns` opcional), no la matriz genérica. Sus reglas
pueden ofrecer botones, escribir una celda (`acciones.approve.color`) y leer la
respuesta con `chosenAction`/`actionCell`.


## Leer la acción elegida (fórmulas y condiciones)

Dos funciones puras, disponibles en fórmulas de entidad y en reglas de
automatización:

- `chosenAction(actions)`: código del botón pulsado, o `null` mientras no hay respuesta.
- `actionCell(actions, 'approve', 'value')`: una celda de una acción (`null` si la acción no existe).

Ejemplo de condición: `{"operator": "formula", "expression": "chosenAction(actions) == 'approve'"}`,
junto con `{"field": "actions", "operator": "changed"}` para que corra solo al responder.
Un botón puede llevar color con la columna extra opcional `color` (`#RRGGBB`).
Cubierto por `AutomationActionMatrixTest`.
