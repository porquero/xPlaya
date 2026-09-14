# 43 — Catálogo de valores para campos `Enum` (B007)

## Pedido

"Continúa con B007" — el ítem de backlog anotado desde docs/14 §6, con
referencia también en docs/42 (donde "Listas" quedó explícitamente fuera
de esa ronda): darle a `FieldType::Enum` un catálogo de valores real,
administrable desde el navegador, para los campos creados desde el
Entity Manager. Hasta acá, `SchemaSynchronizer::addField()` directamente
rechazaba `FieldType::Enum` (`UNSUPPORTED_FIELD_TYPES`) — no se podía
crear un campo Enum administrado en absoluto.

Por tratarse de continuar un ítem de backlog puntual (convención de
`ESTADO.md`), el diseño de abajo es decisión propia, documentada acá y en
los comentarios del código, sin ronda de preguntas previa — mismo criterio
que docs/38/39 (GridStack) y el resto de los `BXXX` de esta sesión.

## Por qué esta arquitectura

**Columna `VARCHAR(100)`, nunca un `ENUM(...)` nativo de MySQL.** Un
`ENUM` nativo fija la lista de valores permitidos en la definición de la
columna: agregar o quitar un valor exige un `ALTER TABLE`. Esto choca de
frente con el motivo por el que este catálogo se pide en primer lugar —
que un administrador cargue/edite/borre valores desde una pantalla, sin
que cada cambio dispare una migración de esquema. Guardando el valor como
texto plano y llevando el catálogo en una tabla aparte, agregar un valor
nuevo es un `INSERT`, no una alteración de columna — mismo criterio ya
aplicado a `FieldFormat` (Teléfono/Correo/Web, docs/42): la restricción
vive en la capa de acceso, nunca en el DDL.

**Tabla propia, `xplaya_field_enum_value`, sin `CHECK` ni `FOREIGN KEY`
hacia `field_definition` (regla 8).** La integridad ("este valor
pertenece a este campo", "este campo es de verdad `Enum`") la garantiza
`Admin\SchemaSynchronizer`, el único punto de entrada de escritura —igual
que toda otra relación entre tablas de catálogo/esquema en este proyecto.
Se evaluó guardar el catálogo como JSON en una columna de
`xplaya_field_definition` en vez de una tabla nueva; se descartó porque
cada edición de un valor puntual (renombrar una etiqueta, borrar uno)
hubiera exigido leer el JSON completo, mutarlo en PHP y regrabarlo entero
— contra el estilo `INSERT`/`UPDATE ... WHERE id = :id` puntual que ya usa
el resto del motor (`xplaya_field_definition` mismo, `xplaya_layout`,
etc.), y hubiera hecho más difícil validar un valor de escritura sin
primero decodificar JSON en cada `RowMapper::toColumns()`.

**`value` inmutable una vez creado, solo `label` se puede corregir.**
Mismo criterio que el nombre lógico de un campo (regla 11): si `value` es
lo que ya quedó grabado en filas existentes, renombrarlo corrompería en
silencio cualquier registro que lo tenga guardado. Borrar un valor es
lógico (regla 9, `deleted=1`) — una fila que ya lo tiene guardado lo
conserva crudo, sin resolver a ninguna etiqueta (degrada con gracia, ver
más abajo).

**Validación permisiva cuando el catálogo está vacío.** Un campo `Enum`
recién creado, antes de que el administrador cargue el primer valor, se
comporta como texto libre — ni el widget del formulario ni
`RowMapper::toColumns()` fuerzan nada. Mismo criterio que `FieldFormat`
con formato `null` (docs/42): la validación de forma es un beneficio
adicional cuando hay catálogo, nunca una razón para bloquear el campo
mientras no lo hay.

**Fuera de alcance a propósito, desde el diseño: `Enum` hardcodeado en
código.** `Task.status` y `User.userType` son `FieldType::Enum`
construidos directamente por sus `*Definition` (no pasan por
`DbEntityMetaProvider::businessFields()`, que es el único lugar que puebla
`$enumOptions`) y siguen usando `ENUM(...)` nativo escrito a mano en
`database/schema.sql` — cero cambios, cero riesgo de regresión. El
catálogo nuevo solo alcanza a un `Enum` creado vía
`SchemaSynchronizer::addField()`.

## Qué se hizo

**`Access\Meta\FieldEnumOption`** (nuevo, value object inmutable):
`$value`/`$label`. `FieldDefinition` gana un noveno parámetro,
`array $enumOptions = []` (`FieldEnumOption[]`), vacío para cualquier
campo que no sea un `Enum` administrado con catálogo cargado.

**Persistencia:** tabla nueva `xplaya_field_enum_value` (`id`,
`field_definition_id`, `value`, `label`, `sort_order`, `created_at`,
`modified_at`, `deleted`) — sin FK, `UNIQUE KEY (field_definition_id,
value)` que persiste incluso a través de un borrado lógico (mismo trade-off
ya aceptado por `uq_field_definition_logical`: el código de un valor
borrado no se puede reusar para ese campo). `SchemaGateway::sqlTypeFor()`
ya no tira `\LogicException` para `FieldType::Enum` — devuelve
`'VARCHAR(100)'`.

**`Access\Contract\FieldEnumValueGatewayInterface` /
`Infrastructure\Persistence\PdoFieldEnumValueGateway`** (nuevos, PDO
plano, mismo estilo que `PdoLayoutGateway`): `findAllActive()` trae TODO
el catálogo de TODOS los campos Enum administrados en una sola consulta
(join contra `field_definition`) — nunca una consulta por entidad ni por
campo, mismo espíritu "un solo `findAll()` por request" que
`LayoutGatewayInterface`/`EntityFormulaGatewayInterface`.
`valuesForField()` (con ids, para la pantalla de administración),
`valueExistsForField()`, `insertValue()`, `updateValueLabel()` (nunca
toca `value`), `deleteValue()` (borrado lógico).

**`Schema\DbEntityMetaProvider`** llama `findAllActive()` una sola vez por
request (memoizado, invalidado junto con el resto de la caché de
metadata) y reparte el resultado por `entityDefinitionId`/`logicalName` al
construir cada `FieldDefinition` — cero consultas extra por campo o por
entidad, incluida la ruta de `enableCustomization()`
(`findExtraFieldsFor()`, docs/18).

**`Access\RowMapper::toColumns()`** gana una segunda validación de FORMA
(la primera fue `FieldFormat` en docs/42), independiente de la de
formato: si el campo es `Enum` con `$enumOptions` no vacío y el valor no
es nulo/vacío, exige coincidencia exacta contra el catálogo
(`assertEnumValue()`) o tira `InvalidEnumValueException` nueva (extiende
`AccessException`, mismo `catch` compartido que ya usan los controladores
de alta/edición y la API JSON — cubre ambas rutas sin tocarlas).

**`Admin\SchemaSynchronizer`:** `UNSUPPORTED_FIELD_TYPES` se reduce a
`[FieldType::Id]` — `Enum` ya es aceptado por `addField()`, con dos
restricciones nuevas de creación: no puede ser `NOT NULL` (el catálogo
todavía no existe en el momento de crear el campo) ni tener
`defaultValue` — y como `editField()` solo puede relajar hacia nullable,
nunca al revés (docs/30), esta restricción es permanente para cualquier
campo Enum creado por acá. Cuatro métodos públicos nuevos:
`enumValuesForField()` (lectura, funciona incluso sobre un campo
deprecado — mismo criterio "mostrar solo-lectura, nunca 404" que
`SchemaEditFieldPageController`), `addEnumValue()` (recorta, rechaza
vacío y duplicado, calcula `sortOrder`), `renameEnumValueLabel()`,
`deleteEnumValue()` — las tres últimas rechazan actuar sobre un campo
deprecado, y `deleteEnumValue()`/`renameEnumValueLabel()` verifican
además que el `valueId` recibido pertenezca de verdad al campo indicado
(defensa en profundidad contra un id de otro campo).

**UI de administración:** un botón nuevo "Valores" en
`entity_detail.html.twig`, visible solo para campos `Enum` no deprecados,
lleva a una pantalla nueva (`SchemaFieldEnumValuesPageController`,
`field_enum_values.html.twig`) con la tabla de valores cargados
(etiqueta editable inline, botón borrar con confirmación) y un formulario
para agregar uno nuevo, con el mismo autocompletado etiqueta→`value` en
`snake_case` que ya usa `field_new.html.twig` para nombre lógico/columna
(docs/42) — blur-triggered, sin pisar `Valor` si ya se editó a mano. Dos
controladores POST más (`SchemaFieldEnumValueEditController`/
`...DeleteController`), mismo patrón flash+redirect que
`SchemaDeleteFieldController`. `SchemaAddFieldPageController::UI_TYPES`
gana la décima entrada, "Lista" (`'enum'`).

**UI de negocio:** un `Enum` administrado con catálogo cargado se renderiza
como `<select>` real, tanto en el formulario de alta/edición
(`Http\EntityFormFields::build()`, mismo mecanismo que ya usa
`assignedUserId`) como en el detalle, donde `EntityDetailPageController`
arma un mapa `enumLabels` (valor crudo → etiqueta, sin consultas extra —
sale de `FieldDefinition::$enumOptions` ya cargado) que
`entity/detail.html.twig` usa para mostrar la etiqueta en vez del valor
crudo, degradando con gracia al valor tal cual si no hay coincidencia
(catálogo vacío, valor legado de un `value` ya borrado, o el `Enum`
hardcodeado en código que nunca pasa por este catálogo).

**Consola:** `xplaya:schema:add-field` deja de excluir `Enum` de los
tipos aceptados — crea el campo con el catálogo vacío, sin forma de
cargar valores por consola todavía (ver "Qué queda fuera").

## Qué queda fuera, a propósito

- **Sin reordenado de valores.** Se agregan en el orden en que se cargan
  (`sort_order` = cantidad ya existente); no hay drag-and-drop ni botones
  subir/bajar. Candidato a backlog nuevo si hace falta en la práctica.
- **`Enum` no es origen ni destino de `changeFieldType()`** (docs/10 §8,
  `SUPPORTED_TYPE_TRANSITIONS` ya lo tenía así, `[]` a ambos lados,
  confirmado sin cambios por `FieldTypeChangeTest`). Convertir un `String`
  existente a `Enum` (o viceversa) sigue sin poder hacerse.
- **Sin forma de cargar valores por consola.** `AddFieldCommand` crea el
  campo, pero cargar el catálogo solo se puede desde
  `/admin/schema/.../enum-values` en el navegador.
- **Sin conexión con el sistema de etiquetas i18n** (`xplaya_label`,
  docs/27/37) — la `label` de cada valor es texto plano en el idioma en
  que se cargó, no una clave traducible. docs/37 había dejado esto
  marcado como bloqueado justamente por la falta de este catálogo; ahora
  que existe, queda técnicamente desbloqueado pero no se hizo en esta
  ronda.

## Qué falta para probarlo

`php -l` en los 19 PHP tocados/nuevos, balance de tags Twig en los 4
templates tocados, `node --check` sobre los 3 bloques de JS inline, y el
barrido de `docs/NN` fuera de `.md` — todos corridos y limpios (2
autocitas a "docs/43" quedaron atrapadas por el propio barrido antes de
que este archivo existiera, y se sacaron). Tests nuevos:
`backend/tests/Integration/FieldEnumValueTest.php` (8 casos: catálogo en
orden vía `EntityMeta`, valor duplicado rechazado, renombrar etiqueta sin
tocar `value`, borrar saca del catálogo, `DataAccess::create()` rechaza un
valor fuera de catálogo, acepta uno cargado, un `Enum` sin catálogo
acepta cualquier string, un `valueId` de otro campo se rechaza, un campo
deprecado no admite cambios al catálogo) y actualización de
`SchemaSynchronizerTest` (el test que asumía que `Enum` era rechazado por
`addField()` se dividió en uno solo-`Id` más tres nuevos sobre las
restricciones de creación de `Enum`). No se corrió `phpunit`/`deptrac`
real (no hay `vendor/bin/phpunit` en este entorno). Antes de dar el ítem
por probado hace falta, como admin:

- Aplicar el `CREATE TABLE xplaya_field_enum_value` nuevo contra la base
  real (no hay mecanismo de migraciones todavía, `database/migraciones/`
  sigue vacío).
- Crear un campo tipo "Lista" desde `/admin/schema/entities/{entidad}/fields/new`,
  confirmar que "Obligatorio" y "Valor por defecto" quedan deshabilitados
  igual que "Texto largo", y que el campo queda `NULL` sin catálogo.
- Entrar a "Valores" desde el detalle de la entidad, cargar 2-3 valores
  (probar el autocompletado etiqueta→código), confirmar que el `<select>`
  aparece en el alta/edición del registro y que el detalle muestra la
  etiqueta, no el código crudo.
- Renombrar una etiqueta y confirmar que un registro ya guardado con ese
  valor muestra la etiqueta nueva sin haberse vuelto a guardar. Borrar un
  valor y confirmar que un registro que ya lo tenía guardado sigue
  mostrando el valor crudo (no rompe, no lo pisa).
- Confirmar que `Task.status`/`User.userType` (los `Enum` de código) no
  muestran botón "Valores" ni cambiaron de comportamiento.
