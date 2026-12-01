# Dependencia dinámica de campos — plan

Estado: **las cuatro fases implementadas** (fases 1 a 3 probadas en el navegador: motor y
persistencia, formulario y detalle que reaccionan al valor de otro campo, y la
pantalla "Dependencias" del administrador de esquema; la fase 4 sumó la
operación `setFieldDependencies` del Setup IA, la skill `agregar-campo` y la
fila de `CLAUDE.md`). Después se sumó el efecto **solo lectura** (docs/87) y el
bloqueo de **registros relacionados** (§12). Pedido de Cristian: que un campo se haga
**visible** u **obligatorio** según el valor de otro, configurable por el
administrador, y que lo que se compara pertenezca al conjunto posible del
campo de referencia (si es una lista, solo contra los valores de esa lista).

## 1. Qué es y qué no es

Una **dependencia** dice: *"el campo A solo se muestra / es obligatorio
cuando el campo B tiene tal valor"*. Tres piezas:

- **Campo afectado (A):** el que cambia de comportamiento.
- **Efecto:** `visible` (se muestra solo si se cumple) u `obligatorio`
  (es requerido solo si se cumple).
- **Condición sobre el campo de referencia (B):** un operador y, cuando
  corresponde, los valores contra los que se compara.

No es un control de acceso. Ocultar un campo por dependencia no lo saca de
`FieldSecurity`: un campo que el rol no puede leer sigue sin poder leerse,
y uno visible por dependencia sigue sujeto a los permisos de siempre. Es una
regla de **forma del dato**, igual que "Requerido" o "Patrón de validación".

## 2. Decisiones de diseño (y por qué)

### 2.1 El conjunto de comparación sale del campo de referencia

El administrador nunca escribe un valor libre: elige entre los que el
campo de referencia admite.

| Campo de referencia | Operadores | Valores que ofrece |
|---|---|---|
| Lista con catálogo (B007) | es / es alguno de / no es alguno de / vacío / no vacío | Solo los valores activos del catálogo |
| Lista con entidad fuente (B034) | es alguno de / no es alguno de / vacío / no vacío | Registros de esa entidad (buscador, no un desplegable de miles) |
| Sí/No | es (Sí o No) | Sí, No |
| Cualquier otro (texto, número, fecha, relación, lista sin catálogo) | vacío / no vacío ("tiene valor") | — |

Un campo Lista **sin** valores cargados se comporta como texto libre en todo
el motor; aquí igual: solo "vacío / no vacío". La razón de no ofrecer `>`, `<`
ni "contiene" en la primera versión es la misma que pidió Cristian: comparar
contra un conjunto cerrado evita reglas que nadie puede validar.

**Validación en el servidor al guardar la regla:** cada valor debe pertenecer
al conjunto del campo de referencia en ese momento (catálogo activo, o
registro existente de la fuente). Un valor fuera del conjunto se rechaza con
un mensaje claro; la interfaz solo ofrece valores válidos, pero el servidor
es quien decide.

### 2.2 Semántica de los dos efectos

- **Visible:** si la condición no se cumple, el campo no se muestra ni se
  envía. Para la regla de negocio, un campo oculto **nunca es obligatorio**
  (la ocultación gana sobre el "Requerido" fijo).
- **Obligatorio:** si la condición se cumple, el campo exige valor. Se suma
  al "Requerido" fijo: si el campo ya es siempre requerido, la dependencia no
  cambia nada. Una dependencia no usa "Valor de respaldo": exige un dato real.
- Varias reglas sobre el mismo campo y el mismo efecto se combinan con **O**
  (basta que una se cumpla). Una regla tiene **una** condición; el "Y" entre
  condiciones queda para una versión posterior (ver §9).
- Visible y obligatorio sobre el mismo campo son independientes: el campo
  puede aparecer con una condición y volverse obligatorio con otra.

### 2.3 Qué pasa con el valor de un campo que se oculta

Decisión a confirmar (§8, pregunta 1). Recomendación: **al guardar, un campo
oculto por dependencia se vacía** (queda en `NULL`). Evita datos fantasma:
un "Motivo de rechazo" que sigue guardado aunque el estado ya no sea
"Rechazado" aparecería en listados, exportaciones y fórmulas. La alternativa
(conservar el valor y simplemente no mostrarlo) es más segura contra pérdida
de datos pero deja esos datos fantasma.

### 2.4 Encadenamiento y ciclos

El campo de referencia puede estar él mismo oculto por otra dependencia. Un
campo oculto cuenta como **vacío** para quien dependa de él, y las reglas se
evalúan en orden topológico (primero las que no dependen de nadie). Al guardar
el conjunto de reglas se rechaza:

- un campo que depende de sí mismo,
- un ciclo (A depende de B y B depende de A),
- un afectado que sea de sistema, interno, calculado o la clave de relación
  bloqueada de un alta embebida.

### 2.5 La aplicación es del servidor; el navegador solo ayuda

La verdad vive en `DataAccess` (reglas 1 y 3 de CLAUDE.md): vale igual para
el formulario humano, la API JSON, una automatización y el Setup IA. El
JavaScript del formulario es comodidad (mostrar, ocultar, marcar con
asterisco), nunca la garantía.

En un **alta** se evalúa contra lo que llega en el envío. En una
**edición** se evalúa contra el registro resultante (lo guardado más los
cambios). Una edición solo exige un campo recién obligatorio cuando **el
propio cambio lo provoca** (el campo de referencia viene en el envío y su
valor cambió); así un registro antiguo que hoy no cumple la regla no impide
editar un campo cualquiera.

### 2.6 Qué se ve en cada pantalla

| Pantalla | Comportamiento |
|---|---|
| Formulario de alta/edición (incluido el modal embebido) | Los campos aparecen y desaparecen al cambiar el de referencia, sin recargar; los obligatorios llevan asterisco; un campo oculto no viaja en el envío. Una fila del layout cuyas celdas quedaron todas ocultas no ocupa espacio. |
| Detalle | Se oculta el campo cuya condición de visibilidad no se cumple con los datos guardados. |
| Listado, exportación, API de lectura | Sin cambio: las columnas no dependen del registro. |
| Layout de detalle/formulario | Sin cambio: el administrador sigue ubicando el campo; la dependencia solo decide si se pinta. |

## 3. Modelo de datos

Una tabla nueva, `xplaya_field_dependency` (nombre vía `TableNaming`,
regla 12; sin llaves foráneas, regla 8; borrado lógico, regla 9):

| Columna | Tipo | Nota |
|---|---|---|
| `id` | VARCHAR(36) | PK, mismo generador de ids que las demás |
| `entity_name` | VARCHAR(60) | entidad a la que pertenece la regla |
| `target_field` | VARCHAR(60) | campo afectado, nombre lógico (camelCase, regla 6) |
| `effect` | VARCHAR(10) | `visible` \| `required` |
| `controller_field` | VARCHAR(60) | campo de referencia, nombre lógico |
| `operator` | VARCHAR(10) | `equals` \| `in` \| `notIn` \| `empty` \| `notEmpty` |
| `values` | JSON NULL | valores de la condición; `NULL` para `empty`/`notEmpty` |
| `created_at`, `modified_at`, `deleted` | | convención de todas las tablas |

Los nombres lógicos de campo son inmutables (regla 11), así que una regla
nunca queda apuntando a un campo renombrado. La migración va en
`database/migraciones/` (regla 15) y `database/schema.sql` se actualiza a la
forma final.

**Por qué una tabla propia y no columnas en `field_definition`:** una
dependencia relaciona dos campos, y debe poder aplicarse también a campos de
entidades definidas en código (Task, User, Role, Label). Es el mismo motivo
por el que fórmulas y layouts tienen tabla propia, no una columna.

## 4. Cambios en el motor (`packages/xplaya-core`)

**Vocabulario (Access/Meta):**
- `FieldDependency` (value object): afectado, efecto, referencia, operador,
  valores. Enums `DependencyEffect` y `DependencyOperator`.
- `EntityMeta` gana `fieldDependencies` (al final del constructor, por el
  mismo motivo posicional que los demás parámetros nuevos).

**Evaluación (Access):**
- `FieldDependencyEvaluator`, PHP puro, sin Symfony ni base de datos: dado el
  conjunto de reglas y un registro, devuelve para cada campo si está visible
  y si es obligatorio. Reutiliza `ValueComparator::equals()/isEmpty()` de las
  automatizaciones, que ya resuelve las comparaciones entre texto, número,
  booleano y vacío — no se duplica esa lógica.
- `RowMapper::toColumns()` recibe el resultado de esa evaluación para saber
  qué campos son obligatorios por dependencia y cuáles hay que vaciar.
  `DataAccess::create()/update()` arman el registro resultante y lo pasan.
- Excepción nueva `ConditionalRequiredFieldException` (extiende
  `AccessException`, se mapea a 422 en `ApiExceptionListener`), con el mensaje
  *"El campo **X** es requerido cuando **Y** es Z."* — más claro que el
  genérico de "Requerido".

**Persistencia (Infrastructure):**
- `FieldDependencyGatewayInterface` en `Access/Contract` y
  `PdoFieldDependencyGateway` (lectura y reemplazo completo por entidad, mismo
  molde que `PdoLayoutGateway`). Se agrega a `ConnectionIsolationPass::ALLOWED`.
- `CompositeEntityMetaProvider::withFieldDependencies()`. **Ojo:** los siete
  `with*()` existentes reconstruyen el `EntityMeta` copiando propiedad por
  propiedad, y ya hubo un bug real por olvidar una (`$editableByDefault`).
  Esta ronda debe sumar el nuevo parámetro a todos y extender el test de PHP
  puro que hace pasar un `EntityMeta` por todas las transformaciones.
- El catálogo de esquema vive en `cache.app`: guardar reglas invalida con
  el mismo `invalidate()` de siempre.

**Administración (Admin):**
- `SchemaSynchronizer::setFieldDependencies(entidad, reglas)`: reemplaza
  **todas** las reglas de la entidad de una vez (un solo "Guardar", como el
  layout y los valores de una lista). Valida todo antes de escribir: campos
  conocidos, efecto/operador coherentes con el tipo del campo de referencia,
  valores dentro de su conjunto (§2.1), sin ciclos ni auto-dependencia (§2.4).
- Al **borrar un campo** (afectado o de referencia) se retiran sus reglas, con
  aviso. Al **borrar un valor de catálogo** que una regla usa, se rechaza el
  borrado indicando qué regla lo usa (alternativa en §8, pregunta 3).

## 5. Pantalla de administración

En `/admin/schema/entities/{Entidad}`, un botón **"Dependencias"** junto a
"Layout". Una sola pantalla: tabla de reglas existentes y un formulario para
agregar, con un único "Guardar" arriba a la derecha (patrón fijo de los
formularios de administración).

Cada regla se lee como una frase y se arma así:

> **Mostrar** *[campo afectado]* **solo si** *[campo de referencia]* *[operador]* *[valores]*

Al elegir el campo de referencia, el operador y los valores se actualizan
según §2.1: para una lista se muestran sus valores como casillas, para Sí/No
dos opciones, para una entidad fuente un buscador. El servidor revalida todo.
Etiquetas visibles con `label()` (nombre, no clave técnica), español con
tuteo, ejemplos genéricos.

## 6. Interfaz de las pantallas de registro

- `EntityFormFields` incorpora al descriptor de cada campo su estado inicial
  (visible/obligatorio evaluado con los valores precargados) y la página recibe
  las reglas como JSON compacto.
- `backend/assets/app.js`: un módulo que, ante cambios en los campos de
  referencia (incluidos checkbox y pickers de relación), reevalúa y muestra u
  oculta la celda completa, deshabilita los inputs ocultos para que no viajen y
  alterna el asterisco. Sirve igual dentro del iframe del modal (B037/B041).
- Un formulario que falla conserva lo escrito y mantiene el estado de
  visibilidad.
- `EntityDetailPageController` oculta en el detalle los campos cuya
  visibilidad no se cumple con el registro guardado.

## 7. Otros consumidores

- **API genérica:** hereda la validación sin cambios en los controladores; un
  `PATCH` que dispara una obligatoriedad devuelve 422 con el mensaje de §4.
- **Automatizaciones:** escriben por `DataAccess`, así que quedan sujetas a las
  mismas reglas. Un `setField` sobre un campo oculto por dependencia lo deja
  vacío al guardar; conviene documentarlo en la ayuda de la acción.
- **Setup IA:** operación nueva `setFieldDependency` en `OperationCatalog`,
  `SetupPlanValidator` y `SetupPlanExecutor`, y el contexto
  (`setup_ia/prompt-contexto.md`) actualizado. Fuera del Setup IA el
  administrador no necesita nada más.
- **Skills del proyecto:** `agregar-campo` debe mencionar las dependencias
  como paso opcional.

## 8. Preguntas abiertas (con recomendación)

**Resueltas por Cristian:** 1 sí, 2 sí, 4 sí, 5 sí. La 3 se resolvió con la
opción A: rechazar el borrado de un valor de catálogo que una regla usa y
nombrar los campos afectados (ya implementado en `deleteEnumValue()`).

1. **¿Un campo oculto se vacía al guardar?** Recomiendo **sí** (§2.3).
2. **Campo de referencia que el rol no puede leer.** Recomiendo que la
   interfaz **no aplique** la dependencia (el campo afectado se muestra normal)
   y que el servidor sí la evalúe con el valor real; un rechazo por esa vía
   nombra el campo de referencia sin revelar su valor.
3. **Borrar un valor de catálogo usado por una regla.** Recomiendo
   **rechazar** y listar qué reglas lo usan, en vez de borrarlas en silencio.
4. **Entidades definidas en código** (Task, User, Role, Label): recomiendo
   permitirlas desde el primer día — la tabla es por nombre de entidad, no
   depende de cómo se defina.
5. **Edición de un registro antiguo que ya no cumple** (§2.5): recomiendo
   exigir solo cuando el cambio lo provoca.

## 8.1 Notas de la fase 1

- Un campo oculto cuya columna no admite NULL no se vacía: el valor enviado se
  descarta y se conserva el que ya había.
- Un campo que el actor no puede editar nunca se le exige por dependencia (no
  podría llenarlo); el servidor sí lo oculta y lo vacía si corresponde.
- `setFieldDependencies()` valida el conjunto de valores contra el catálogo de
  una lista y contra Sí/No; que un registro de la entidad fuente de una lista
  exista lo debe comprobar quien llama (la pantalla de la fase 3), porque
  `SchemaSynchronizer` no lee registros.
- Al borrar un campo se retiran sin aviso las reglas que lo nombran; el aviso
  llega con la pantalla de la fase 3.
- Los mensajes de rechazo nombran el campo de referencia y los códigos de la
  condición, nunca el valor real del registro.

## 9. Fuera de alcance de la primera versión

- Varias condiciones por regla con "Y"/"O" anidados.
- Operadores de orden (`>`, `<`), "contiene" y comparación contra otro campo.
- Referencia a un campo de otra entidad (a través de una relación).
- Otros efectos (valor por defecto, filtrar las opciones de una lista según
  otra). El de solo lectura ya existe (docs/87). La tabla y los enums quedan
  preparados para sumar más.
- Importación masiva: no hay importación genérica todavía.

## 10. Fases y pruebas

**Fase 1 — motor y persistencia.** Tabla y migración, value objects,
`FieldDependencyEvaluator`, gateway, `withFieldDependencies()` y su prueba de
no-pérdida, validación y guardado en `SchemaSynchronizer`, aplicación en
`DataAccess`/`RowMapper`, excepción y mapeo a 422.
*Pruebas:* unitarias del evaluador (cada operador, vacío, booleano, número vs.
texto, ocultación en cadena, ciclos), de la validación de dominio por tipo de
campo de referencia, y del `with*()`; integración de `create()`/`update()`
(obligatorio por dependencia, ocultación que vacía, edición que no bloquea un
registro antiguo) y de la API (422).

**Fase 2 — pantallas de registro.** Estado inicial en el descriptor, módulo de
`app.js`, detalle. *Pruebas:* recorrido en el navegador de alta, edición,
modal embebido y detalle; revisión con el agente qa-ux.

**Fase 3 — administración.** Pantalla "Dependencias" con conjuntos dinámicos
por tipo de campo, y limpieza al borrar campos/valores.

**Fase 4 — Setup IA y documentación.** Operación del plan, prompt de
contexto, skill `agregar-campo`, fila en `CLAUDE.md`.

Cada fase deja el sistema funcionando; la 1 y la 2 juntas ya cubren el caso de
uso completo con reglas cargadas por el Setup IA o por SQL, y la 3 lo vuelve
autoservicio.

## 11. Riesgos a vigilar

- **Divergencia navegador/servidor:** la evaluación existe en PHP y en JS. Se
  mitiga serializando las reglas ya normalizadas y probando ambos lados con el
  mismo conjunto de casos.
- **Registros antiguos:** nada se migra ni se rechaza retroactivamente; las
  reglas rigen hacia adelante (§2.5).
- **Rendimiento:** la evaluación es sobre el registro en memoria y un puñado
  de reglas por entidad; el catálogo ya va en `cache.app`, así que no suma
  consultas por petición.

## 12. Bloquear registros relacionados

Estado: **implementado**. El efecto "solo lectura" (docs/87) cubre los campos del
propio registro, pero el panel de registros relacionados de un padre ("Nuevo
{hijo}", "Seleccionar registros relacionados", "Quitar", "Editar" en el modal)
seguía disponible con el padre en un estado cerrado (pagado, aprobado, anulado).

### 12.1 Qué cambia

- `target_field` de `xplaya_field_dependency` acepta también el **nombre de una
  relación** del padre. Sin cambio de esquema: ya era texto libre; solo se valida
  en la aplicación.
- Solo con el efecto `readonly`; la condición y los operadores no cambian y la
  condición sigue mirando un campo del propio padre. Con otro efecto se rechaza.
- Solo las relaciones que declaró un administrador (`RelationDefinition::$isManaged`):
  panel de Uno a Muchos, Muchos a Muchos con tabla puente propia y el lado Uno a Uno
  recíproco. Las hardcodeadas (equipos y roles de un usuario) ya tienen su propia
  pantalla y se ignoran. Si el nombre existe como campo y como relación, manda el campo.
- Al borrar la relación se borran las dependencias que la bloqueaban.

### 12.2 Qué significa "bloqueada"

Con la condición cumplida, desde el padre no se puede: agregar ("Nuevo {hijo}"),
seleccionar (picker y vínculo de un existente), quitar (por fila, también en Muchos a
Muchos) ni modificar (modal "Editar"). El panel sigue visible con su listado y los
enlaces al detalle de cada hijo. También se oculta "Eliminar" del panel (solo UX).

### 12.3 Cumplimiento en el servidor

Un intento sobre una relación bloqueada se **rechaza con un error explícito**
(`RelationLockedException`, 403 en las pantallas, 422 en la API); no se ignora en
silencio, porque cada operación es una acción puntual y descartarla dejaría a la
persona creyendo que se hizo. La comprobación vive en `DataAccess`, no en los
controladores:

- `attachManyToMany()` / `detachManyToMany()`.
- `attachByForeignKey()` / `detachByForeignKey()` (nuevos; los controladores de
  vincular y quitar ya no hacen el `update()` del hijo por su cuenta).
- Alta y edición de un hijo con contexto de padre (`parentType`/`parentId`/
  `parentRelation`): los controladores consultan `assertRelationUnlocked()`.
- El actor Sistema queda exento, igual que con los campos.

### 12.4 Interfaz

`relatedSections()` entrega `locked` y `lockedBy` (campo, operador y valores de la
regla que se cumple) por relación; con `locked` los permisos de agregar, seleccionar,
quitar, editar y eliminar del panel salen en falso, así que la plantilla no pinta
ni los botones ni sus modales, y muestra "Esta relación está bloqueada mientras ...".
El estado se calcula al cargar la página; el servidor es el árbitro final. En la
pantalla de administración, "Campo afectado" agrupa "Campos" y "Registros
relacionados", y este último solo se habilita con el efecto "Solo lectura".

### 12.5 Límites

- **No bloquea la edición directa del hijo** (`/entities/{hijo}/{id}/edit`, la API
  del hijo ni su borrado): la regla pertenece al padre y el hijo no la conoce. Cubrirlo
  exigiría que una dependencia del hijo use un campo del padre como controlador
  (por ejemplo `padre.estado`), un cambio mayor que se decidirá aparte.
- Un solo nivel: el bloqueo no se propaga a los hijos de los hijos.
- No es una regla de permisos: se suma a los permisos de rol, nunca los reemplaza.
