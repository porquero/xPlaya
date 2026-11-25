# 82 — Validar un nombre de campo borrado antes del DDL

Reporte de Cristian: al agregar un campo Moneda `total` en `Venta` con la columna
`total_moneda`, el formulario lanzó un `PDOException` (`Duplicate entry
'<entidad>-total' for key uq_field_definition_logical`) en vez de un mensaje.

## Causa

- `Venta` tuvo un campo `total` que se borró (borrado lógico, `deleted = 1`).
- `uq_field_definition_logical (entity_definition_id, logical_name)` cuenta las
  filas borradas: un nombre borrado no se puede reutilizar (limitación ya
  aceptada, ver `database/schema.sql`).
- `fieldExists()` solo mira filas vigentes, así que el chequeo previo decía
  "libre". `provisionField()` corre el `ALTER TABLE` primero y la definición
  después: la columna `total_moneda` quedó creada, y el `INSERT` falló.

Con la columna `total` el sistema sí avisaba bien ("La columna física ya
existe"), porque ese chequeo va contra `information_schema`.

## Qué se hizo

- `SchemaGatewayInterface::deletedFieldExists()` (implementado en
  `SchemaGateway`): hay una fila borrada con ese nombre lógico.
- `SchemaSynchronizer::assertLogicalNameFree()` rechaza un nombre vigente o
  borrado, con un mensaje claro. Lo usan `provisionField()` (agregar campo,
  crear relación) y `changeFieldType()`, siempre antes de tocar la base.
- `addCurrencyField()` valida los tres nombres del paquete (`{base}`,
  `{base}MonedaId`, `{base}Convertido`) y sus tres columnas antes de crear el
  primero. Antes, un choque en el segundo o el tercero dejaba el monto creado.
- Tests nuevos en `SchemaSynchronizerTest`.

Sin cambio de esquema ni migración.

## Limpieza de una base ya afectada

Una falla anterior dejó una columna física sin campo (en el caso de Cristian,
`total_moneda` en la tabla de `Venta`). Se quita a mano con `ALTER TABLE ...
DROP COLUMN`, después de confirmar con `SHOW COLUMNS` que ningún campo la usa.

## Para probar

1. Crear un campo en una entidad, borrarlo y volver a crear uno con el mismo
   nombre lógico: el formulario muestra "fue borrado", y la tabla no gana
   ninguna columna.
2. Lo mismo con un campo Moneda cuyo `{base}Convertido` choque con un campo
   borrado: no se crea ninguno de los tres.
