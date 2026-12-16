# 127 - Reglas de selección

Para un lubricentro con `Producto` y `Venta`: al elegir el producto de una venta no deben aparecer los que tienen `activoVenta` en falso, pero esa condición no vale para toda relación hacia `Producto`.

## Decisión

Un filtro **por entidad destino**, con **varias reglas con nombre**, y cada relación decide cuál usa. No es una condición escrita en cada relación (repetida) ni un filtro global que valga para todo.

- **Regla**: nombre + árbol de condiciones con grupos Y/O anidados (hasta 3 niveles y 20 condiciones) + «rechazar también al guardar» (por defecto sí) + «por defecto».
- **Por defecto**: una regla por entidad puede marcarse así; la heredan todas las relaciones hacia esa entidad.
- **Por relación** (en la entidad que elige): *Heredar* (la regla por defecto), *Sin regla* o *una regla concreta*.
- Solo cuentan las relaciones donde se elige un registro: «uno a muchos / muchos a uno» (el lado que guarda la clave) y «muchos a muchos» creada desde el Entity Manager.

## Qué toca y qué no

- Filtra lo que **ofrece el buscador** (selector de una relación y «Seleccionar registros relacionados») y, si la regla lo pide, **rechaza al guardar** (alta/edición por pantalla, API, importación CSV, vincular desde el detalle) con `SelectionRuleException` (422 en la API).
- **No** cambia el listado de la entidad, ni los registros ya vinculados. Al guardar solo se comprueba un vínculo que se pone o cambia: editar otro campo de una venta cuyo producto dejó de cumplir la regla sigue funcionando.
- No es control de acceso: nunca da acceso a un registro que el actor no pueda leer (el permiso se aplica antes).
- La condición se traduce a SQL con parámetros enlazados en un único lugar (`SelectionRuleCompiler`), así el buscador y el rechazo al guardar usan exactamente la misma regla.

## Piezas

`Access/Selection/` (`SelectionRule`, `SelectionGroup`, `SelectionCondition`, `SelectionOperator`, `SelectionRuleCompiler`, `SelectionRules`), `Access/Contract/SelectionRuleGatewayInterface.php`, `Infrastructure/Persistence/PdoSelectionRuleGateway.php`, `Admin/SelectionRuleAdministrator.php`, `Access/Exception/SelectionRuleException.php`, `DataAccess::searchLabel()` (parámetros `forEntityType`/`forRelation`), `DataAccess::assertSelectableLinks()`, `Http/Controller/EntityPickerSearchController.php` (`forEntity`/`forRelation`), `backend/assets/app.js`, pantallas `Http/Controller/SchemaEntitySelection{Rules,Relations}PageController.php` y `Resources/views/admin/schema/entity_selection_{rules,relations}.html.twig`, menú «Layout» de la entidad.

## Esquema

`database/migraciones/127-reglas-de-seleccion.sql`: `xplaya_selection_rule` y `xplaya_selection_rule_relation` (sin llaves foráneas). No es repetible (`CREATE TABLE`); las etiquetas sí.

## Pendiente

Operadores sobre fechas relativas («hoy», «últimos 30 días»), condiciones sobre campos de otra entidad, y la ayuda contextual de las dos pantallas.
