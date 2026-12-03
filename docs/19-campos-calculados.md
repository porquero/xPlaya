# 19 — Campos calculados

Pedido de Cristian: poder recalcular campos en distintos eventos (creado
y/o actualizado), configurable desde la administración de la entidad, con
la idea original de un textarea de ancho completo con código PHP libre
más un archivo de funciones permitidas ("por seguridad... solo es para
ejecutar scripts simples").

Antes de implementar se discutió el mecanismo, porque "filtrar por nombre
de función contra un archivo de texto" no es la barrera que parece: no
toca `include`/`require`, backticks, variables variables, acceso a
superglobales, ni `new` sobre cualquier clase autoloaded de la app — y
PHP no tiene un `eval()` sandboxeado real, así que quien pudiera escribir
ahí tendría, de hecho, RCE sobre el servidor detrás del mismo `ROLE_ADMIN`
del Entity Manager (docs/17). Es exactamente el caso que docs/04 §1 ya
describe para otra restricción: sin escape hatch de filesystem, toda
restricción tiene que ser un invariante real del sistema, no una
advertencia en un formulario.

Se optó por el camino que EspoCRM mismo eligió para su "Formula" —no PHP
libre, un lenguaje de expresión restringido— sobre
`Symfony\Component\ExpressionLanguage`, ya en el stack de Symfony.

**Corrección de diseño (importante):** el primer corte de esto guardaba
una fórmula por campo, con una pantalla por campo abierta desde un ícono
en la fila de la tabla del detalle de entidad. Cristian lo corrigió:
"tiene que ser un campo para la entidad, hacerlo campo a campo no es
mantenible en el tiempo" — que es, además, literalmente lo que pedía el
mensaje original ("un tab... que contenga un campo de ancho completo...
de acuerdo al evento"). El diseño de abajo es el corregido: **un script
por entidad por evento**, no uno por campo.

## 1. Dónde vive esto (regla 13)

`Access/`, `Schema/` y `Admin/` no importan Symfony (regla 13, CLAUDE.md) —
es lo que permite que existan como paquete recortado sin arrastrar el
motor de esquema dinámico (docs/11 §4). `ExpressionLanguage` es Symfony,
así que la implementación real vive en `Infrastructure/Formula/`, detrás
de una interfaz nueva en `Access/Contract`, exactamente el mismo patrón
que ya usan `SchemaLockInterface`/`SchemaJobDispatcherInterface`:

- `Access/Contract/FormulaEvaluatorInterface` — `evaluate(string $script,
  EntityMeta $meta, array $record): array` y `validate(string $script,
  EntityMeta $meta): void`. `DataAccess` y `Admin/SchemaSynchronizer`
  solo ven esto.
- `Infrastructure/Formula/SymfonyFormulaEvaluator` — la implementación
  real, la única clase de todo esto que importa
  `Symfony\Component\ExpressionLanguage\*`.
- `Infrastructure/Formula/ComputedFieldFunctions` — el catálogo de
  funciones, un `ExpressionFunctionProviderInterface`.
- `Access/Contract/EntityFormulaGatewayInterface` — persistencia de los
  dos scripts por entidad (§2), mismo patrón que
  `SchemaGatewayInterface`.
- `Infrastructure/Persistence/EntityFormulaGateway` — implementación PDO
  simple de esa interfaz. Está en el allowlist de
  `ConnectionIsolationPass` (mismo criterio que `SchemaGateway`, docs/10
  §7): `CompositeEntityMetaProvider` necesita esto para armar `EntityMeta`,
  y `EntityMeta` es justo lo que `DataAccess` necesita para saber qué
  fórmulas tiene una entidad — pasar por `DataAccess` acá sería
  circular, así que no puede ir por ese camino.

**La seguridad no está en un archivo de texto con nombres permitidos —
está en que el catálogo de funciones registradas en el `ExpressionLanguage`
es código, revisado como cualquier otro cambio.** Una expresión no puede
invocar nada que no esté registrado ahí: sin `new`, sin acceso a clases,
sin loops, sin I/O — con una única excepción, deliberada y documentada
(`related()`, §4).

## 2. Almacenamiento: una tabla nueva, a nivel de entidad

`xplaya_entity_formula` (nueva, independiente de
`xplaya_entity_definition`/`xplaya_field_definition`):

```sql
CREATE TABLE xplaya_entity_formula (
    entity_name        VARCHAR(100) NOT NULL,
    formula_on_create  TEXT         NULL,
    formula_on_update  TEXT         NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Una fila por entidad (PK = `entity_name`), no por campo — de ahí el
cambio de diseño. `formula_on_create`/`formula_on_update` son
independientes entre sí: una entidad puede tener uno, el otro, los dos, o
ninguno. Que sea independiente de `xplaya_entity_definition` significa
que **cualquier entidad que el motor reconozca puede tener fórmulas** —
de código o de base, gestionada o no por el Entity Manager (docs/17/18) —
porque no depende de que la entidad tenga fila propia ahí.

`EntityMeta` (Access/Meta) gana `formulaOnCreate`/`formulaOnUpdate` como
los dos últimos parámetros opcionales de su constructor (`?string`,
default `null`). El docblock de la clase aclara que estos dos campos los
llena únicamente `CompositeEntityMetaProvider` leyendo
`xplaya_entity_formula` — nunca `EntityDefinition::toMeta()` ni
`DbEntityMetaProvider` directamente — para que quede en un solo lugar la
fusión entre "qué campos tiene la entidad" (código + `field_definition`)
y "qué fórmulas tiene" (`entity_formula`).

`CompositeEntityMetaProvider::all()` llama a
`EntityFormulaGatewayInterface::findAll()` **una sola vez por request**
(se memoiza junto con el resto de `all()`) y le pega los dos scripts a
cada `EntityMeta` ya armado — evita un N+1 aunque haya cien entidades.

### 2.1. Para tu base ya existente

Correr el `CREATE TABLE` de arriba. **Esto reemplaza cualquier
instrucción anterior de `ALTER TABLE xplaya_field_definition ADD COLUMN
formula_on_create/formula_on_update`** que se haya sugerido antes de la
corrección de diseño — si llegaste a correr esa `ALTER TABLE`, esas dos
columnas quedan sin uso y se pueden dropear cuando quieras, no las lee
nada.

Y hace falta instalar la dependencia nueva (agregada a
`packages/xplaya-core/composer.json`, pero no estaba en el `vendor/` —
solo la traían como sugerida otros paquetes):

```
composer require symfony/expression-language
```
(desde `backend/`, o donde corras composer para este proyecto).

## 3. El formato del script

Cada script es texto plano, una línea por campo:

```
campoLógico: expresión
```

Líneas vacías y las que empiezan con `#` se ignoran (comentarios). Un
mismo campo no puede aparecer dos veces en el mismo script. Las dos
cosas son errores de guardado (`validate()`), no silenciosos — un script
mal formado nunca llega a `xplaya_entity_formula`.

Ejemplo real, script de "al crear" para `Contact`:

```
nombreCompleto: firstName ~ ' ' ~ lastName
montoConImpuesto: monto * 1.19
```

`ExpressionLanguage::evaluate()` evalúa **una** expresión a **un** valor
— no tiene noción de sentencias ni asignación. La ergonomía de "un solo
script fija muchos campos" que pidió Cristian sale de que
`SymfonyFormulaEvaluator` parsea el script en líneas y llama a
`evaluate()` una vez por línea, coleccionando los resultados — no de que
`ExpressionLanguage` sea, de fondo, un lenguaje de scripting completo. Es
deliberado: el modelo de seguridad (`ComputedFieldFunctions`, §4) nunca
tiene que crecer para cubrir asignación, secuencia o control de flujo,
solo más funciones de solo lectura.

Un campo ya calculado en una línea anterior queda visible para las
líneas siguientes del mismo script (se evalúan de arriba hacia abajo,
propagando resultados) — el mismo comportamiento que tiene el Formula de
EspoCRM dentro de un mismo guardado.

## 4. El catálogo de funciones (v1)

`upper`, `lower`, `trim`, `round`, `abs` (envoltorios directos de PHP vía
`ExpressionFunction::fromPhp()`), `coalesce(...)` (variádica, devuelve el
primer valor no nulo y no vacío), `now()` (datetime actual en formato
`Y-m-d H:i:s`, el mismo que ya esperan `RowMapper`/PDO para
`FieldType::DateTime`), y `related(relationName)` (§5). El operador de
concatenación de texto de `ExpressionLanguage` es `~` (como Twig), así que
`firstName ~ ' ' ~ lastName` funciona sin ninguna función extra.

Agregar una función nueva es agregar un caso en
`ComputedFieldFunctions::getFunctions()` — código revisado, nunca texto
libre en un campo de configuración.

## 5. `related()` y el bypass de ACL deliberado

Solo relaciones `BelongsTo` y `LinkParent` son legibles desde una fórmula
— son las únicas que resuelven por una columna que el registro ya trae al
momento de escribirse (`Contact.accountId` para la relación `account`,
`Task.parentType`/`parentId` para `parent` — la misma convención de
nombres que ya usan esas dos, nunca declarada aparte en
`RelationDefinition`). `HasMany`/`ManyToMany`/`PolymorphicChildren` son
colecciones del lado inverso (todas las Tasks de una Account, por
ejemplo) y **no se pueden leer desde una fórmula en esta versión** —
`related()` tira `FormulaException` con un mensaje explícito si se
intenta. Agregar/contar sobre una colección queda como límite conocido,
no como bug, para una vuelta futura.

La lectura en sí corre con **acceso elevado**, decisión tomada
explícitamente con Cristian: un campo calculado es una regla de negocio
que un administrador definió, no una consulta del actor que dispara el
evento — su resultado tiene que ser el mismo sin importar quién creó o
editó el registro, igual que un trigger de base de datos. Mecánicamente,
`SymfonyFormulaEvaluator::resolveRelated()` llama a
`EntityGatewayInterface::fetchRow($table, $id, scope: null)` — `null` ya
significa "sin predicado de ACL" en esa interfaz, no es un caso especial
inventado acá — y traduce la fila con `RowMapper::toPayload()` marcando
todos los campos Standard como legibles (`EntityMeta::securableFieldNames()`).
Es el mismo tipo de bypass documentado y acotado que
`DataPrivacy::viewPersonalData()` (docs/08 §2): deliberado, angosto, con
un límite que no se puede cruzar — `Internal` sigue siendo `Internal`
siempre, `RowMapper::toPayload()` lo excluye incondicionalmente sin
importar qué se le pase como "legible". Un campo calculado no puede leer
`User.passwordHash` de una Account relacionada más de lo que puede
leerlo un payload de API normal.

`FormulaEvaluatorInterface::validate()` usa
`ExpressionLanguage::parse($expression, $names)` línea por línea, con la
lista de campos de la entidad como `$names` (excluyendo `Internal`,
`referenceableFieldNames()`) — esto ya rechaza, al guardar, una fórmula
que referencia un campo que no existe o que es `Internal`, antes de que
un administrador se entere recién cuando un registro real dispare el
evento. `validate()` también rechaza, por separado, cualquier línea que
asigne a un campo que no existe o es `Internal` (mismo chequeo, del lado
izquierdo del `:`).

## 6. Dónde se engancha: `DataAccess::create()`/`update()`

`DataAccess::applyComputedFields()` (privado) corre **antes** del bloque
`transactional()`, así que un script roto aborta la escritura entera sin
tocar la base — igual que `RowMapper::toColumns()` siendo todo-o-nada.
Llama a `FormulaEvaluatorInterface::evaluate()` **una vez** con el script
completo del evento correspondiente (`$meta->formulaOnCreate` o
`$meta->formulaOnUpdate`) y sobreescribe incondicionalmente
`$columns[columna]` para cada campo que el script haya calculado; lo que
haya mandado el cliente para ese campo (si el rol lo dejó pasar por
`toColumns()`) nunca sobrevive a esto. Si la entidad no tiene script para
ese evento (`null`), `applyComputedFields()` es un no-op.

- **`create()`**: corre después de que `id`/`created_by_id`/
  `modified_by_id`/`assigned_user_id` ya están en `$columns`, para que el
  script de creado pueda referenciarlos.
- **`update()`**: el "record" que ve el script es la fila existente
  (`fetchRow()`, ya la traía `update()` para el scope de fila) con los
  cambios de esta llamada encima — no solo `$changes` — para que una
  línea del script pueda depender de un campo que esta llamada no tocó.

`DataAccess` y `Admin\SchemaSynchronizer` ganan `FormulaEvaluatorInterface`
como dependencia de constructor (autowired — no hay ningún
`new DataAccess(...)` a mano en el código ni en los tests de integración).
`Admin\SchemaSynchronizer` gana además `EntityFormulaGatewayInterface`.

## 7. `SchemaSynchronizer::setEntityFormulas()`

Único método de escritura, a nivel de entidad:

```php
setEntityFormulas(string $entityName, ?string $formulaOnCreate, ?string $formulaOnUpdate): void
```

Valida que la entidad exista (`EntityMetaProviderInterface::has()`),
valida cada script no nulo con `FormulaEvaluatorInterface::validate()`
contra el `EntityMeta` de esa entidad, y recién ahí persiste vía
`EntityFormulaGatewayInterface::setFormulas()` (un
`INSERT ... ON DUPLICATE KEY UPDATE` sobre `xplaya_entity_formula`). No
hay equivalente a `isFieldManaged()` porque no aplica: al ser
independiente de `field_definition`, **cualquier** entidad reconocida
por el motor es candidata, gestionada por el Entity Manager o no.

## 8. Pantalla nueva

**`/admin/schema/entities/{entity}/formula`** (GET/POST, una sola
pantalla por entidad — `SchemaEntityFormulaPageController`): dos
textareas de ancho completo, uno por evento ("Al crear" / "Al
actualizar"), cada uno con el script completo de esa entidad para ese
evento. El detalle de entidad (`entity_detail.html.twig`) tiene un botón
de acción "Fórmulas" (siempre visible, no depende de si la entidad es
`managed`) con un badge "configuradas" cuando ya hay algo guardado en
cualquiera de los dos eventos.

## 9. Qué queda fuera de esta versión

- Agregación sobre relaciones colección (`HasMany`/`ManyToMany`/
  `PolymorphicChildren`) — solo lectura singular vía `BelongsTo`/
  `LinkParent` (§5).
- Llamadas a algo fuera del sistema (APIs externas) — descartado con
  Cristian desde el planteo inicial, nunca estuvo en el catálogo.
- Un "probar fórmula" contra un registro real antes de guardar — hoy la
  única validación al guardar es sintáctica (`parse()` por línea), no una
  ejecución de prueba. `validate()` ya atrapa un typo de nombre de campo,
  pero no un `related()` sobre una relación del tipo equivocado (eso solo
  se ve al evaluar contra un registro real).
- Recomputar en cascada un campo calculado que depende de OTRO campo
  calculado en una entidad relacionada (el `related()` de un script lee
  el valor ya persistido de la entidad relacionada, no lo recalcula).

## 10. Verificación sugerida

1. Correr el `CREATE TABLE xplaya_entity_formula` de §2 y
   `composer require symfony/expression-language`.
2. Entrar a `/admin/schema/entities/Contact` (o cualquier entidad) y
   abrir el botón "Fórmulas".
3. En "Al crear", pegar algo simple sobre un campo de texto existente:
   `nombreCompleto: firstName ~ ' ' ~ lastName`. Guardar, confirmar que
   redirige al detalle y que el botón "Fórmulas" ahora muestra el badge
   "configuradas".
4. Crear un Contact real desde `/entities/Contact` (docs/14) y confirmar
   que `nombreCompleto` sale con el valor calculado, ignorando lo que se
   haya tipeado a mano en ese campo del formulario.
5. Probar `related()`: agregar una línea como
   `industria: related('account').industry` (si Account tiene un campo
   `industry`) y confirmar que trae el valor de la Account relacionada
   sin importar el rol del usuario que crea el Contact.
6. Forzar un error: guardar un script con un nombre de campo que no
   existe (o una línea sin ":") y confirmar que `setEntityFormulas()` lo
   rechaza al guardar (nunca llega a `xplaya_entity_formula`), mostrando
   el mensaje inline en la misma pantalla.

## Funciones de texto

El catálogo suma `left`, `substr`, `word`, `len`, `replace` y `alnum`, todas de solo lectura y sin acceso a datos; con un valor vacío o un número inválido devuelven texto vacío. Detalle, límites y ejemplos en `docs/manual-formulas.md`. Una expresión puede escribirse en varias líneas (cada entrada empieza con `campo:`), y una fórmula que arma códigos no garantiza unicidad.
