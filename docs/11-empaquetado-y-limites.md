---
title: Empaquetado y límites — qué es xPlaya frente a EasyAdmin, API Platform y un paquete propio
fecha: 2026-09-01
estado: estructura aplicada; corte en paquetes pendiente
---

# 1. EasyAdmin y API Platform: referencia, no competencia

Las dos son maduras, las dos generan CRUD, y ninguna de las dos resuelve el problema de xPlaya. Conviene dejar escrito por qué, porque es la pregunta que va a volver.

## EasyAdmin resuelve el problema de más arriba

EasyAdmin genera un backoffice a partir de entidades **Doctrine ya compiladas**: lee sus atributos por reflection en tiempo de build y arma formularios, listados y filtros. Eso presupone justo lo que acá es la incógnita — que las entidades existen como clases PHP en disco, escritas por un desarrollador, desplegadas con el código.

xPlaya trabaja una capa más abajo: el catálogo de entidades es **dato**, no código, porque el administrador lo edita en caliente (docs/10 §5). Una entidad nueva no puede esperar a un despliegue ni a un `composer dump-autoload`.

Y la distinción no es sólo de origen, es de *momento*. La reflection ocurre una vez, al compilar el contenedor; una definición en tabla cambia entre dos requests. Un generador que asume lo primero no se adapta a lo segundo bajando de nivel: falla por diseño.

Dicho eso, **EasyAdmin sigue siendo el techo natural**: el día que xPlaya exponga sus entidades como algo que EasyAdmin pueda consumir, se apila encima sin conflicto. Resuelve un problema *sobre* el nuestro, no el mismo.

Un matiz que conviene tener presente antes de intentarlo: EasyAdmin no sólo asume clases, asume el **ORM**. Los permisos de xPlaya son predicados SQL sobre filas y máscaras sobre campos (docs/03), aplicados en el gateway. Encima del ORM habría que reimplementarlos como filtros de Doctrine, y ahí es donde se pierde la garantía de que ninguna consulta escapa al alcance. O sea que el apilamiento es real pero no es gratis, y el punto de encuentro tendría que ser una API, no el ORM.

## API Platform es la referencia de empaquetado

De API Platform no se toma la funcionalidad, se toma **cómo está partida**:

- Separa `api-platform/core` —el bundle instalable— de la distribución completa. Quien quiere sólo el motor instala el primero y no arrastra Docker, cliente admin ni esqueleto.
- Expone **interfaces** en vez de acoplar a una implementación. `ProviderInterface` dice "de acá salen los datos" y quien la implementa decide si es Doctrine, Elasticsearch o un array.

Ese segundo punto es exactamente el patrón que ya aplica `EntityMetaProviderInterface` entre `Access` y `Schema`: el motor declara que necesita un `EntityMeta` por nombre de entidad, y hoy lo satisface `EntityRegistry` leyendo clases; mañana lo satisface un registro que lee `entity_definition`. El motor no se entera (docs/04 §1).

Con el prefijo `Provider` hay una precisión que hacer, porque el nombre puede confundir: el `ProviderInterface` de API Platform provee **datos de una operación**; el nuestro provee **metadatos de una entidad**. Se parecen en la forma —una interfaz que desacopla al consumidor del origen— y no en el contenido. Vale como referencia de estilo, no como contrato equivalente.

# 2. Estructura: monolito modular

Un solo paquete Composer (`playa/xplaya-core`), namespaces internos por responsabilidad:

```
packages/xplaya-core/
├── composer.json
└── src/
    ├── XplayaCoreBundle.php
    ├── Access/          ← el motor: permisos de fila y de campo
    │   ├── DataAccess.php  ScopeResolver.php  FieldSecurity.php
    │   ├── RowMapper.php   GlobalPermissionResolver.php  UserContext.php
    │   ├── Contract/    ← las interfaces que el motor DECLARA necesitar
    │   ├── Meta/        ← EntityMeta, FieldDefinition, TableNaming...
    │   ├── Permission/  ← Action, AccessLevel, GlobalPermission...
    │   ├── Query/       ← QueryCriteria, ScopePredicate, ResultCollection
    │   └── Exception/
    ├── Schema/          ← el productor de metadatos
    │   ├── EntityDefinition.php  EntityRegistry.php
    │   ├── Definition/  ← las 6 entidades fijas
    │   └── (SchemaSynchronizer.php — docs/10, sin implementar)
    ├── Admin/           ← Entity Manager (vacío por ahora)
    ├── Infrastructure/  ← DBAL, PDO, IdGenerator
    ├── Security/        ← puente con Symfony Security
    └── DependencyInjection/
```

## La única regla que importa

**`Access/` no importa nada de `Schema/`.** Un solo sentido: `Schema → Access`, nunca al revés. `Admin/` puede ver las dos.

## Una consecuencia que parece rara y no lo es

`EntityMeta` vive en `Access/Meta/`, no en `Schema/`. La primera lectura dice que los metadatos son asunto del esquema. Pero si `EntityMeta` viviera en `Schema`, entonces `Access` —que lo consume en cada consulta— importaría de `Schema`, y la regla se cae en el primer archivo.

La inversión es deliberada y es la misma de API Platform: **el consumidor declara el contrato, el productor lo cumple**. `Access` dice "necesito un objeto con tabla, campos y visibilidades"; `Schema` se encarga de fabricarlo. Por eso `Access/Contract/` y `Access/Meta/` son parte del motor y no del esquema.

Es también lo que hace que la promesa de la Fase 2 sea verdad y no un deseo: el registro que lea `entity_definition` va a implementar una interfaz que ya existe, en un namespace que no toca.

# 3. Deptrac: el límite se verifica, no se recuerda

Un límite arquitectónico que sólo vive en un documento dura hasta el primer apuro. `deptrac.yaml` en la raíz declara las capas por namespace y rompe el build ante cualquier import que cruce una frontera no declarada. `Access` no lista **ninguna** capa: se tipa contra sus propias interfaces y alguien más las satisface.

Esto sostiene la disciplina de paquetes separados mientras el corte real todavía se está acomodando, sin pagar por adelantado el costo de partir el repo.

```
backend\vendor\bin\deptrac analyse --config-file=deptrac.yaml
```

## Lo que encontró al primer intento

No fue teoría. La primera corrida falló con una violación real y una segunda apareció al leer los imports:

**`Access\DataAccess` dependía de `Infrastructure\IdGenerator`.** Llamaba a `IdGenerator::generate()` de forma estática al crear un registro. Compilaba, pasaba los tests, y era exactamente la clase de dependencia que hace imposible publicar `Access` por separado. Dos costos, no uno:

- `Access` quedaba atado a `Infrastructure`, la frontera que justamente habilita el corte del §4.
- Una llamada estática no se sustituye en un test: no había forma de fijar el id de un registro creado y afirmar sobre él.

Se resolvió como corresponde y no tapándola en la configuración: `Access\Contract\IdGeneratorInterface` declara lo que el motor necesita, `Infrastructure\IdGenerator` la implementa, el contenedor las une. De paso, el formato del id pasa a ser sustituible —ULID, UUIDv7— sin tocar el motor.

**`Infrastructure\DbalEntityGateway` importaba `Schema\EntityDefinition`** sin usarlo: quedaba de una versión anterior y sólo sobrevivía en un comentario. Un import muerto no rompe nada hoy; es la línea que alguien completa mañana sin darse cuenta de que está cruzando una capa. Se eliminó.

Vale la pena registrar el patrón, porque se repite: **las dos violaciones eran invisibles a los tests**. Los tests prueban comportamiento, y el comportamiento era correcto. Lo que estaba mal era una propiedad estructural, y para eso hace falta una herramienta que mire la estructura.

# 4. Cuándo partir en paquetes independientes

No es una fecha. Es un hecho concreto: **el momento en que alguien quiera instalar `Access` —el motor de permisos de fila y campo— en un proyecto que no quiere el Entity Manager dinámico**, típicamente sobre entidades Doctrine tradicionales.

Ahí corresponde un *subtree-split* —como hacen Symfony y API Platform— y publicar `playa/xplaya-access` como paquete aparte, manteniendo un único repositorio de desarrollo.

Mientras eso no pase, partir ahora sólo agrega dos `composer.json`, dos ciclos de release y una versión que sincronizar, a cambio de una modularidad que deptrac ya garantiza.

Hay una precondición que no está lista y conviene anotarla ahora: para que ese `xplaya/access` sirva sobre entidades Doctrine, alguien tiene que fabricar un `EntityMeta` desde metadatos de Doctrine. Es una implementación más de `EntityMetaProviderInterface`, no un cambio en el motor — pero es trabajo real, y es lo que convierte el corte en algo útil en vez de en un paquete que nadie puede usar solo.

# 5. Prefijo de tablas

Toda tabla del motor lleva un prefijo configurable, `xplaya_` por defecto: `xplaya_entity_type`, `xplaya_role_permission`, `xplaya_account`. Instalar el bundle sobre una base que ya tiene tablas no puede colisionar por nombre — y `user`, `role` y `task` están entre los nombres más disputados que existen.

Se decide en `config/packages/xplaya_core.yaml`:

```yaml
xplaya_core:
    table_prefix: 'xplaya_'   # cadena vacía = sin prefijo, como Espo
```

## Un solo punto de traducción

`TableNaming` (en `Access/Meta/`) es lo único que convierte un nombre lógico en uno físico, igual que `EntityMeta::columnFor()` es lo único que traduce campos a columnas (docs/04 §1). Una `EntityDefinition` declara `'account'` y nunca sabe con qué prefijo se instaló la instancia.

Se inyecta en los cuatro lugares que nombran una tabla: `EntityRegistry` (al construir cada `EntityMeta`), `ScopeResolver` (el subquery de `entity_team`), `PdoPermissionGateway` y `DbalEntityGateway`.

## Tres detalles que costarían caro después

**Las tablas puente también se prefijan.** Es el caso que se olvida: la tabla de la entidad se prefija a la vista, pero `account_contact` y `entity_team` viven dentro de una `RelationDefinition` y no saltan a la vista. Si quedaran sin prefijo, la entidad se leería bien y sólo fallarían las relaciones — un síntoma difícil de leer. `toMeta()` las prefija junto con la tabla principal, y hay un test que lo afirma con un prefijo distinto del de por defecto.

**El prefijo se concatena en el SQL, no se liga.** Un identificador no puede ser un placeholder. Por eso `TableNaming` valida la forma en el constructor —minúsculas, `[a-z0-9_]`, termina en guión bajo— en vez de confiar en quien escribe el YAML. Es configuración, y la configuración de un cliente la edita gente que no leyó el código.

**Cambiarlo después de instalar no renombra nada.** Deja al motor consultando tablas que no existen. Es una decisión de instalación, no un ajuste, y así está anotado en el `info()` del nodo de configuración.

## Lo que queda por decidir

`schema.sql` trae el prefijo por defecto escrito a mano. Si alguien instala con otro prefijo, ese archivo miente. Hoy es tolerable porque `schema.sql` es un artefacto de arranque, y el dueño real de la creación de tablas va a ser `SchemaSynchronizer` (docs/10). Pero mientras eso no exista, la instalación con prefijo distinto es un procedimiento manual, no un cambio de una línea.

# 6. Lo que este documento no decide

- **Si `Admin/` se queda en el núcleo.** Está declarado como capa y vacío. Si el Entity Manager termina siendo un bundle aparte, la capa se muda; el límite ya está puesto, que es lo que importa.
- **Cuándo hacer el split.** El §4 da la señal, no la fecha.
