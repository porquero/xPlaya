# B048 · Botones opcionales del panel de registros relacionados

## Pedido de Cristian (verbatim)

> En el panel inferior de una entidad padre, los botones como
> #create-child-modal, #attach-modal u otro en el futuro son opcionales
> según contexto del proceso y relación padre-hijo. Agrega a en
> layout/small-list la opción de mostrar/ocultar estos botones.

Al preguntarle si la granularidad debía ser por relación padre-hijo
específica o por entidad hija global, contestó:

> Bien ya había pensado en la segunda opción, pero creí que sería para
> una siguiente iteración, porque ya pensaba en extender más las vistas,
> por ejemplo layouts específicos para un equipo específico. En relación
> a esto pienso en dejarlo en un apartado aparte de la entidad (similar a
> como lo maneja Espo en
> https://docs.espocrm.com/administration/layout-manager/#different-layouts-for-teams-portals),
> pero en este caso solo para equipos y entidades padre.

Y, al elegir entre las tres opciones concretas de alcance para esta
ronda (apartado nuevo por relación / toggle dentro de Relaciones / solo
extender layout/small-list):

> La opción 1 pero también modificar la vista layout/small-list para
> también mostrar/ocultar globalmente, que sería el primer caso de uso
> que se usaría.

Es decir: las DOS cosas, no una en vez de la otra - un default GLOBAL en
layout/small-list (el caso de uso más común) más un apartado nuevo y
propio de la entidad PADRE para pisarlo, relación por relación, cuando
haga falta. El "por equipo" que menciona (inspirado en el Layout Manager
de EspoCRM) queda deliberadamente para una iteración futura - esta ronda
no toca equipos en absoluto.

## Qué había antes

El panel de registros relacionados (`EntityDetailPageController::
relatedSections()`, pintado por `entity/detail.html.twig`) mostraba,
para cada relación elegible (HasMany por clave foránea, o ManyToMany
administrada vía Entity Manager):

- El botón **"Nuevo {hijo}"**, ya condicionado por `canCreateChild`
  (permiso real de creación) - pero sin ninguna forma de ocultarlo aparte
  de quitarle el permiso.
- El botón **"Seleccionar registros relacionados"** (attach), sin
  NINGUNA condición - se mostraba siempre, para toda relación, sin
  excepción.

No existía ningún mecanismo para desactivar uno solo de estos botones
en un contexto puntual (por ejemplo: una relación donde adjuntar un
registro existente no tiene sentido de negocio, o donde crear un hijo
desde ese panel específico se quiere evitar).

## Qué se hizo

### 1. Default global en layout/small-list

`xplaya_entity_small_list_layout` (la tabla de B041, ya usada para las
columnas de la tabla compacta) gana dos columnas nuevas:
`show_create_button` y `show_attach_button` (`TINYINT(1) NULL` - `NULL`
es "sin definir", equivale a mostrado). Se leen/escriben junto con las
columnas, siempre en un solo golpe (`SmallListLayoutGatewayInterface::
findAll()`/`save()`), y se exponen en `Access\Meta\Layout` como
`$smallListShowCreateButton`/`$smallListShowAttachButton`.

La pantalla "Lista compacta" (`layout/small-list`,
`SchemaEntityLayoutSmallListPageController`) gana dos checkboxes nuevos
("Mostrar 'Nuevo {entidad}'" / "Mostrar 'Seleccionar registros
relacionados'"), mismo patrón de checkbox que `personalData`/`required`
en `Schema{Add,Edit}FieldPageController` (`$request->request->
has(...)`). El formulario de "Restablecer al valor por defecto" de esa
misma pantalla lleva dos `<input type="hidden">` replicando el estado
actual de los checkboxes - sin eso, restablecer las columnas apagaría de
paso los dos botones, porque `setSmallListColumns()` guarda columnas y
flags siempre juntos.

### 2. Excepción puntual por relación: "un apartado aparte de la entidad"

Tabla nueva `xplaya_relation_button_layout`, clave compuesta
(`parent_entity`, `relation_name`), sin llave foránea (instrucción 8 -
mismo motivo que la tabla de arriba no tiene FK hacia
`xplaya_entity_definition`: una FK hacia `xplaya_relation_definition`
dejaría afuera toda relación declarada en código). `NULL` en ambos
flags es "heredar" - y a propósito nunca se persiste una fila con los
dos en `NULL`: `PdoRelationButtonLayoutGateway::saveAll()` borra esa
fila en vez de guardarla, para no acumular filas que no cambiarían nada
leídas de vuelta.

Pantalla nueva **"Botones de relaciones"**
(`SchemaEntityLayoutRelationsPageController`, ruta
`/admin/schema/entities/{entity}/layout/relations`), agregada como un
quinto ítem del dropdown "Layout" de la entidad PADRE (el comentario que
ya estaba en `entity_detail.html.twig` desde B041 anticipaba
exactamente esto: "agregar una vista nueva el día de mañana... es
agregar un `<li>` más acá"). Lista solo las relaciones que de verdad
llegan a tener estos botones en el panel (misma condición exacta que
`relatedSections()` usa para armar cada sección), y por cada una ofrece
un `<select>` de TRES estados - "Heredar" / "Mostrar" / "Ocultar" - por
botón, no un checkbox: "heredar" es un estado real y distinto de
"mostrar", no la ausencia de una marca. Un único "Guardar" para todas
las relaciones de la entidad a la vez
(`SchemaSynchronizer::setRelationButtonLayout()`), mismo criterio "todo
en un solo golpe" que B046. El botón "Nuevo" ni siquiera se ofrece para
una relación ManyToMany (nunca tiene ese botón, ver `canCreateChild`).

`setRelationButtonLayout()` valida TODO antes de escribir: cada nombre
de relación enviado tiene que ser una relación elegible de la entidad
padre, y tienen que estar TODAS las elegibles - ni una de más ni una de
menos, porque el formulario siempre manda su estado completo.

### 3. Resolución de la cadena completa

`Access\Meta\RelationDefinition` gana dos propiedades nuevas,
`$showCreateButton`/`$showAttachButton` (`?bool`, `null` = heredar), y
dos métodos puros: `effectiveShowCreateButton(bool $entityDefault)` /
`effectiveShowAttachButton(bool $entityDefault)` - devuelven la
excepción propia si existe, si no el default que les pasan. Quien arma
ese default es `EntityDetailPageController::relatedSections()`, que ya
tiene `$targetMeta` (la entidad hija) a mano:

```php
'showCreateButton' => $relation->effectiveShowCreateButton($targetMeta->layout->smallListShowCreateButton ?? true),
'showAttachButton' => $relation->effectiveShowAttachButton($targetMeta->layout->smallListShowAttachButton ?? true),
```

`Schema\CompositeEntityMetaProvider` completa `$relation->
showCreateButton`/`$showAttachButton` de cada relación de cada entidad
leyendo `xplaya_relation_button_layout` una sola vez por request
(`RelationButtonLayoutGatewayInterface::findAll()`), DESPUÉS de que
`$meta->relations` ya tiene tanto las relaciones hardcodeadas de código
como las administradas vía Entity Manager - así una excepción puede
pisar cualquiera de las dos por igual. El motor solo ve `EntityMeta`
(instrucción 10): ni el controlador de detalle ni la plantilla saben
que existe la tabla de excepciones, solo leen los dos booleanos ya
resueltos.

`entity/detail.html.twig` combina esto con el permiso real:
`{% if section.canCreateChild and section.showCreateButton %}` para
"Nuevo" (el permiso sigue siendo la última palabra), y
`{% if section.showAttachButton %}` para "Seleccionar registros
relacionados" - que antes no tenía NINGUNA condición propia. El modal
de attach (`#attach-modal-{{ section.name }}`) también queda dentro de
ese mismo `if`, para no dejar en el DOM un modal sin ningún botón que
lo abra.

**Esto no es un control de seguridad** - es puramente de flujo/UX,
igual que ocultar una columna en un layout: un actor que conoce la
URL/endpoint de attach directamente sigue pudiendo usarlo si el permiso
real (`DataAccess`) se lo permite. Lo que cambia es solo si el botón
aparece.

## Corrección: `ConnectionIsolationPass`

`PdoRelationButtonLayoutGateway` quedó registrado en `services.yaml` con
`$pdo: '@xplaya.pdo'` pero SIN sumarlo a
`DependencyInjection\CompilerPass\ConnectionIsolationPass::ALLOWED` -
Cristian lo encontró al correr el contenedor por primera vez
(`ConnectionIsolationPass.php line 230`, "receives the database
connection..., which is not allowed"). Corregido agregando la entrada,
con la misma justificación exacta que ya tiene `PdoSmallListLayoutGateway`
justo arriba en esa lista: `Schema\CompositeEntityMetaProvider` necesita
este gateway para poblar `RelationDefinition::$showCreateButton`/
`$showAttachButton` sobre `EntityMeta::$relations`, y `EntityMeta` es lo
que `DataAccess` mismo necesita para saber cómo es una entidad - no puede
pasar por `DataAccess` tampoco (mismo ciclo de bootstrapping que ya
documentan `PdoLayoutGateway`/`PdoListLayoutGateway`/
`PdoSmallListLayoutGateway`/`PdoSmallDetailLayoutGateway`).

## Qué NO se tocó

- El "por equipo" que Cristian menciona como iteración futura - no hay
  ningún concepto de equipo en `xplaya_relation_button_layout` ni en
  `xplaya_entity_small_list_layout`. Cuando llegue esa ronda, lo natural
  es sumar una columna `team_id` (nullable) a alguna de estas dos tablas
  o a una tercera, sin tocar el mecanismo de herencia que ya existe acá.
- `EntityRelationAttachController`/`EntityCreatePageController` - el
  enforcement real de permisos sigue exactamente igual.
- `canCreateChild`/`canEditChild` - siguen calculándose igual que
  siempre; `showCreateButton` es una condición ADICIONAL, nunca un
  reemplazo.

## Tests nuevos

- `backend/tests/Unit/Access/Meta/RelationDefinitionTest.php` (PHP
  puro, sin base): `effectiveShowCreateButton()`/
  `effectiveShowAttachButton()` heredan el default dado cuando son
  `null`, y un valor explícito (`true`/`false`) pisa ese default en
  cualquier dirección.
- `backend/tests/Integration/SchemaSynchronizerTest.php`: los dos flags
  de `setSmallListColumns()` se reflejan en `Layout`;
  `setRelationButtonLayout()` rechaza una relación no elegible (el lado
  BelongsTo) y un payload incompleto (falta una relación elegible); un
  guardado válido se refleja en `EntityMeta::relation()->
  showCreateButton/showAttachButton`; volver los dos flags de una misma
  relación a `null` limpia la excepción (ejercita el camino de borrado
  de fila de `PdoRelationButtonLayoutGateway::saveAll()`); un
  `parentEntity` desconocido se rechaza.

## Qué falta para probarlo

Correr la migración `database/migraciones/72-botones-opcionales-en-panel-de-relaciones.sql`
sobre una base ya existente (una instalación nueva ya sale con la forma
final en `database/schema.sql`), y en el navegador:

1. Entrar a `/admin/schema/entities/{una entidad con hijos}/layout/small-list`
   y destildar alguno de los dos checkboxes nuevos - confirmar que el
   botón correspondiente desaparece del panel de esa entidad como hijo,
   en CUALQUIER padre.
2. Entrar al dropdown "Layout" de la entidad PADRE → "Botones de
   relaciones", elegir "Ocultar"/"Mostrar" para una relación puntual, y
   confirmar que esa relación puntual queda distinta del resto (que
   siguen heredando el default global del paso 1).
3. Confirmar que "Heredar" vuelve a seguir el default global si después
   se cambia en layout/small-list.
