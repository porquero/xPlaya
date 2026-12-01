# Solo lectura de campos

Estado: **implementado** (B057). Pedido de Cristian: (1) un efecto más para las
dependencias entre campos (docs/86), "solo lectura según el valor de otro", y
(2) una opción en el campo para marcarlo de solo lectura para el usuario, útil
para campos que calcula el sistema.

## 1. Dos mecanismos, un mismo significado

**Solo lectura = las personas y las integraciones externas no lo escriben; el
sistema sí.** El sistema es el actor "Sistema" que usan las fórmulas y las
reglas automáticas (`SystemRecords::USER_ID`). Se eligió así porque el caso de
uso es un campo que *mantiene el sistema* (un saldo que ajusta una regla, una
fecha sellada por una fórmula): si ni una regla pudiera escribirlo, no serviría.

Distinto de `FieldDefinition::$computed` (el valor convertido del campo
Moneda), que nadie escribe a mano, ni siquiera una regla.

### 1.1 Marca fija del campo

- `field_definition.read_only` (migración `87-solo-lectura-de-campos.sql`),
  `FieldDefinition::$readOnly`, escrita por
  `SchemaSynchronizer::setFieldReadOnly()` (sin DDL, editable siempre).
- Casilla "Solo lectura" al crear un campo y en "Editar campo"; operación
  `setFieldReadOnly` del Setup IA.
- `DataAccess::withoutReadOnly()` la saca de lo editable de una persona: el
  formulario la muestra como texto con la etiqueta "Solo lectura", y un guardado
  externo que la escriba se rechaza como cualquier campo no editable.
- Un valor por defecto sí se aplica al crear.

### 1.2 Efecto "solo lectura" de una dependencia

- `DependencyEffect::ReadOnly` (`readonly`), `DependencyState::$readOnly`. Un
  campo oculto por otra dependencia nunca está de solo lectura (ni es
  obligatorio).
- En el formulario, el módulo de `app.js` deshabilita el campo (y el buscador
  de una relación) y muestra la etiqueta "Solo lectura".
- En el servidor, `DataAccess::dropDependencyReadOnly()` **ignora** lo que una
  persona envíe para ese campo y conserva el valor guardado. Se ignora y no se
  rechaza porque un formulario no envía un campo deshabilitado, y las casillas
  Sí/No sin marcar siempre viajan como "No": rechazar rompería guardados
  legítimos. Una integración externa recibe éxito sin que el campo cambie.
- Si un mismo campo es obligatorio y de solo lectura a la vez, no se exige: no
  se puede pedir lo que la persona no puede escribir.

## 2. Qué no cambia

- Los permisos por rol y por campo (`role_permission_field`) siguen igual: esto
  se suma a ellos.
- `adjustNumeric()` y todo lo que ejecuta el actor Sistema no se ve afectado.

## 3. Pendiente (B056)

Dependencias sobre campos calculados: ver `ESTADO.md`.
