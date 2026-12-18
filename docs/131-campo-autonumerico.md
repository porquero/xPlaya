# 131 — Campo autonumérico (folio) y enlace de relaciones al importar

Pedido: numeración correlativa automática (un folio) en cualquier entidad, sin armarla con fórmulas ni contadores a mano, y cargar datos históricos conservando sus folios.

## Qué es

Un campo de texto con formato `autonumber` (`FieldFormat::Autonumber`, misma columna `VARCHAR` de siempre). El administrador lo agrega desde «Agregar campo → Autonumérico (folio)» (o con `type: autonumber` en Setup IA) y define:

- **Prefijo** (opcional, hasta 20 caracteres: letras, números y `- _ . /`), por ejemplo `OC-`.
- **Dígitos del número** (0 a 15; por defecto 6): `97` con 6 dígitos da `000097`.
- **Siguiente número**: el primero que recibirá un registro nuevo. Sirve para continuar una numeración que ya existe (`2167`).

## Reglas

- El contador vive en `xplaya_field_sequence` (una fila por entidad y campo), no en `field_definition`. Se toma con un solo `UPDATE … LAST_INSERT_ID(next_number)+1` sobre la misma conexión del guardado: dos altas simultáneas nunca reciben el mismo número, y si el guardado se deshace el número se devuelve. Si un guardado falla fuera de una transacción puede quedar un hueco en la numeración.
- Se asigna al **crear**, antes de las fórmulas (una fórmula puede leerlo, por ejemplo para armar un código).
- Un valor **traído con el registro** (importación o API) se respeta si no está en uso; si ya existe, se rechaza con `DuplicateAutonumberException` (422 en la API). El contador salta los folios ya tomados.
- **No se edita**: ni por formulario, ni por API, ni por reglas. En el alta no aparece; en la edición se ve de solo lectura.
- El campo lleva un índice único sobre (columna, `deleted`): un folio de un registro borrado puede reutilizarse, y la base garantiza que dos registros vivos no lo compartan.
- Siempre anulable y sin valor por defecto; no admite patrón de validación.
- En la pantalla de edición del campo se pueden cambiar prefijo, dígitos y siguiente número; los folios ya asignados no se modifican.

## Importación

- Una columna del CSV puede traer el folio de un campo autonumérico: se importa tal cual (si no está en uso), así se cargan los folios históricos.
- Una columna que apunta al registro padre (relación «pertenece a», por ejemplo la cotización de una orden) acepta el **id**, el **folio** de un campo autonumérico del destino o su **nombre** (primera columna del listado). Debe existir ya y ser único; si no, esa fila se rechaza con su motivo. Por eso conviene importar primero el padre y después el hijo.

## Piezas

`Access/Meta/{FieldFormat,Autonumber}.php`, `Access/Contract/FieldSequenceGatewayInterface.php`, `Infrastructure/Persistence/PdoFieldSequenceGateway.php`, `Access/Exception/DuplicateAutonumberException.php`, `Access/DataAccess.php` (`assignAutonumbers()`), `Admin/SchemaSynchronizer.php` (`addField()`, `setAutonumber()`, `autonumberSettings()`), `SchemaGatewayInterface::addUniqueKey(withDeleted)`, `Http/Controller/Schema{Add,Edit}FieldPageController.php`, `Access/Import/CsvImporter.php`, Setup IA (`SetupPlanValidator`, `SetupPlanExecutor`, `OperationCatalog`, `prompt-contexto.md`), `database/migraciones/131-campo-autonumerico.sql`.


## Importación: Lista con entidad fuente

Una columna de un campo Lista cuyas opciones salen de otra entidad (por ejemplo una moneda) acepta el id, el folio o el nombre que identifica ese registro, igual que una columna «pertenece a». Así un CSV puede traer «USD» en vez del id interno.
