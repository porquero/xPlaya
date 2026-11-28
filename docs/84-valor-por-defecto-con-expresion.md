# 84 — Valor por defecto calculado con una expresión

Pedido de Cristian: que el campo `turnoId` de `Venta` y `OrdenTrabajo` se complete solo con el turno de caja (`TurnoCaja`) abierto de quien está guardando. Se evaluaron tres caminos y se eligió una expresión por campo.

## Por qué no las otras dos

- **`requiredDefault`**: es un texto fijo, no evalúa nada. Se deja como está (valor literal de respaldo).
- **Fórmula de la entidad**: corre al crear *y* al editar, corre después de validar "Requerido" (un campo requerido ausente se rechaza antes de que la fórmula lo complete) y no precarga el formulario.
- **Reglas automáticas**: solo reaccionan después de guardar, corren como "Sistema" (no saben quién estaba conectado) y tampoco tienen búsqueda por filtro.

## Qué se construyó

Una columna nueva, `default_expression`, en `xplaya_field_definition`, editable en cualquier momento desde "Editar campo" (metadata pura, sin DDL sobre la tabla de la entidad). La expresión usa el mismo lenguaje que las fórmulas, más dos funciones nuevas que solo existen para este uso:

- `currentUser()`: el id de quien está guardando.
- `lookup('Entidad', {campo: valor, ...})`: el id del registro más reciente de esa entidad que cumple *todos* los filtros (igualdad), o nulo. Se lee con los permisos de quien guarda, nunca con más.

Ejemplo: `lookup('TurnoCaja', {assignedUserId: currentUser(), estado: 'abierto'})`. Para un campo de lista, el filtro usa el valor guardado, no la etiqueta.

## Comportamiento

- Al abrir el formulario de alta, el valor se precarga (`EntityCreatePageController::defaultValues()`, la expresión gana sobre `requiredDefault`).
- Al guardar (`DataAccess::create()`), si el campo llega ausente o vacío se completa con la expresión, también por la API y en campos que no están en el layout. Lo que la persona escribió siempre gana.
- Solo se aplica a campos que quien guarda puede escribir.
- Si la expresión falla o no encuentra nada, el campo queda vacío: un valor por defecto roto nunca impide crear un registro. Si el campo es "Requerido" sin valor de respaldo, aparece el mensaje de siempre.
- La expresión se valida al guardar el campo (largo máximo 500, sintaxis); `currentUser()`/`lookup()` fuera de este uso son un error.
- Aplica a cualquier tipo de campo.

## Dónde está

`Access/Meta/FieldDefinition.php` (`$defaultExpression`), `Access/DataAccess.php` (`evaluatedDefaults()`, `expressionDefaults()`), `Infrastructure/Formula/SymfonyFormulaEvaluator.php` (`currentUser`, `lookup`), `Admin/SchemaSynchronizer.php::setFieldDefaultExpression()`, `Infrastructure/Persistence/SchemaGateway.php`, `Http/Controller/{SchemaEditFieldPageController,EntityCreatePageController}.php`, `Resources/views/admin/schema/field_edit.html.twig`.

## Migración

`database/migraciones/84-valor-por-defecto-con-expresion.sql` (`ALTER TABLE ... ADD COLUMN default_expression`). No es idempotente. `database/schema.sql` ya trae la forma final.

## Fuera de alcance

- No se ofrece al *crear* un campo, solo al editarlo.
- Los filtros de `lookup()` son solo igualdad; si hay varios resultados se toma el más reciente.
- Un campo del Setup IA no puede declararla todavía.

## Pruebas

Tres tests de integración en `SchemaSynchronizerTest` (turno abierto de quien guarda frente a otro usuario y un turno cerrado, sin resultado, y validación/borrado de la expresión).
