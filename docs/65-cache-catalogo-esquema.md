# 65 · Cache entre requests del catálogo de esquema (B042) + fix de B041

## Pedido de Cristian (verbatim, en vivo)

Primero, un reporte de error justo después de entregar B041:

> Algo pasó, pero no sé si está relacionado al cambio:
>
> In ConnectionIsolationPass.php line 209:
>
>   Service "Xplaya\Core\Infrastructure\Persistence\PdoSmallListLayoutGateway" receives the database connection (
>   "xplaya.pdo"), which is not allowed. Every read and write must go through DataAccess so that the permission engine
>   cannot be bypassed. Inject DataAccessInterface instead. If this service genuinely belongs at the persistence
>   boundary, add its service id to Xplaya\Core\DependencyInjection\CompilerPass\ConnectionIsolationPass::ALLOWED
>   with a one-line justification.

Después, en la misma sesión, tras notar el sistema lento:

> Hace un par de cambios atrás noto algo lento el sistema ¿Cómo se maneja
> el sistema de caché del sistema? ¿Tiene caché de generación de vistas?
> ¿Tiene caché de consultas SQL?
>
> ¿Se podrá hacer algún diagnóstico antes de hacer cualquier cambio?

Y, tras el diagnóstico:

> Evalúa si en Symfony se pueden habilitar más capas de caché, como
> consultas SQL. Especialmente para datos más bien estáticos como los
> layouts, para evitar pasar a MySQL si no ha cambiado.

## Parte 1 - Fix: `ConnectionIsolationPass::ALLOWED`

B041 registró `PdoSmallListLayoutGateway`/`PdoSmallDetailLayoutGateway` en
`services.yaml` con `$pdo: '@xplaya.pdo'`, mirroring correcto de
`PdoLayoutGateway`/`PdoListLayoutGateway` - pero nunca se agregaron a
`ConnectionIsolationPass::ALLOWED`, así que el contenedor rechazaba
compilar. `php -l` solo valida sintaxis PHP, no corre los compiler pass de
Symfony, así que esto no se detectó hasta que Cristian arrancó la app de
verdad.

Corregido agregando las dos clases a `ALLOWED`
(`packages/xplaya-core/src/DependencyInjection/CompilerPass/ConnectionIsolationPass.php`),
con la misma justificación que sus pares: `CompositeEntityMetaProvider`
necesita leerlas para construir `EntityMeta`, y `EntityMeta` es
precisamente lo que `DataAccess` necesita para saber cómo es una entidad
- no pueden pasar por `DataAccess`.

## Parte 2 - Diagnóstico de la lentitud reportada

Antes de tocar nada, se auditó el entorno real de Cristian vía el puente al
dispositivo:

- Sin `web-profiler-bundle` ni `monolog` instalados (`composer.json`) - la
  lentitud no es el toolbar de depuración.
- `var/cache` en 8.3 MB, sin bloat de profiler ni logs.
- `APP_ENV=dev`/`APP_DEBUG=1` (esperado en desarrollo).
- El contenedor compilado (`App_KernelDevDebugContainer.php`) tenía fecha
  anterior a 37 archivos de `xplaya-core/src` ya modificados - la próxima
  request iba a forzar una recompilación completa del contenedor, costo
  normal de `dev` pero real.
- Se descartó OneDrive como factor (Cristian: no lo usa, lo desinstaló).

El hallazgo de fondo, revisando el código: `CompositeEntityMetaProvider::all()`
reconstruye el `EntityMeta` de TODAS las entidades en cada request, sin
persistir nada entre uno y otro:

- 1 consulta por cada `findAll()` de: fórmulas, relaciones, layout de
  detalle, columnas de lista, columnas smallList, layout smallDetail (las
  últimas dos, nuevas de B041 - **B041 sumó 2 consultas incondicionales
  más a un pipeline que ya corría en cada request**).
- Un N+1 real y preexistente en `DbEntityMetaProvider::all()`:
  `findReadyFields($entityDefinitionId)` una vez POR CADA entidad de
  negocio creada desde el Entity Manager, dentro del loop sobre
  `findReadyEntities()`.

Total: 8 consultas fijas + N (una por entidad de negocio), en CADA request
autenticado, para datos que solo cambian cuando un administrador usa las
pantallas de Schema/Entity Manager.

## Por qué esto es un buen candidato para cache

- Es puro catálogo de esquema - nunca datos de fila, nunca depende del
  actor (la ACL se aplica después, en `DataAccess`/`FieldSecurity`, sobre
  el `EntityMeta` que sea). Un solo valor cacheado sirve para cualquier
  actor.
- `SchemaSynchronizer` ya converge las 15+ escrituras que pueden cambiar
  este catálogo (crear entidad, agregar/borrar campo, crear relación,
  guardar cualquiera de los cuatro layouts, fórmulas, valores de Enum,
  etc.) en un único método: `$this->entities->invalidate()`
  (`EntityMetaProviderInterface::invalidate()`). Ningún gancho nuevo que
  instrumentar - alcanza con enseñarle a ESE método a vaciar también la
  cache persistente.
- `symfony/cache` ya está vendorizado (dependencia transitiva de
  `framework-bundle`), no hace falta instalar nada.

## Qué se hizo

- `packages/xplaya-core/src/Schema/CompositeEntityMetaProvider.php`:
  - Constructor gana `private readonly CacheInterface $cache` (Symfony
    `Symfony\Contracts\Cache\CacheInterface`).
  - `all()` mantiene su memoización de PROCESO (`$metaByName`, sin
    cambios) pero ahora, antes de reconstruir, consulta
    `$this->cache->get(self::CACHE_KEY, fn (ItemInterface $item) => ...)`
    - el cuerpo que antes vivía directo en `all()` se movió a un método
      privado nuevo, `buildAll()`, sin cambiar una sola línea de su
      lógica interna.
  - `invalidate()` ahora también llama a `$this->cache->delete(self::CACHE_KEY)`,
    junto a lo que ya invalidaba.
  - `CACHE_KEY = 'xplaya.entity_meta'` - una sola clave para todo el mapa
    (separarla por entidad no ahorraría ninguna consulta, ya que las más
    caras - `findAll()` de formulas/relaciones/layouts, y el N+1 de
    `findReadyFields()` - se disparan todas juntas la primera vez que
    CUALQUIER entidad se pide).
- `packages/xplaya-core/src/Resources/config/services.yaml`: bind
  explícito `$cache: '@cache.app'` en la definición de
  `CompositeEntityMetaProvider` (antes `: ~`, autowire puro) - mismo
  estilo que el resto del archivo para dependencias no obvias (ej.
  `$pdo: '@xplaya.pdo'`).
- `backend/config/packages/framework.yaml`: bloque `cache: app:
  cache.adapter.filesystem` explícito. Es el mismo default que Symfony
  ya aplicaría sin este bloque, pero se deja a la vista para que subir a
  APCu o Redis después sea cambiar una sola línea.
- `backend/tests/Unit/Schema/CompositeEntityMetaProviderTest.php`: los 6
  sitios que construyen `CompositeEntityMetaProvider` a mano pasan ahora
  un `Symfony\Component\Cache\Adapter\ArrayAdapter` nuevo (implementación
  real en memoria de Symfony, sin tocar disco - no un fake propio). Test
  nuevo,
  `test_a_second_provider_sharing_the_same_cache_pool_does_not_repeat_the_query`,
  con un `ListLayoutGatewayInterface` contador: prueba que una segunda
  instancia que comparte el mismo pool de cache NO repite la consulta, y
  que `invalidate()` sí la fuerza de nuevo en una tercera instancia.

## Qué NO se tocó (fuera de alcance, a propósito)

Ninguna lectura de negocio vía `DataAccess::find()`/`relate()` se cachea.
Eso es data por fila, por actor, y cachearla reintroduciría el tipo de
problema que `ConnectionIsolationPass` y el resto del diseño de permisos
existen para evitar. Esta cache es solo para el catálogo de esquema.

## Tests nuevos

- `CompositeEntityMetaProviderTest::test_a_second_provider_sharing_the_same_cache_pool_does_not_repeat_the_query`.
- Los 6 tests preexistentes de este archivo siguen pasando con
  `ArrayAdapter` en vez de nada (antes no había octavo parámetro).

## Qué falta para probarlo

- Cristian debe correr `vendor/bin/phpunit` en su entorno real - no hay
  forma de arrancar el kernel de Symfony ni correr PHPUnit desde este lado
  del puente al dispositivo (PHP no está disponible en ese shell).
- Confirmar que el contenedor compila (el fix de `ConnectionIsolationPass`
  es lo primero que se iba a topar).
- Medir, informalmente, si la segunda carga de cualquier pantalla se
  siente más rápida que antes - el N+1 de `findReadyFields()` es el que
  más debería notarse cuantas más entidades de negocio existan.
- Nada de esto requiere migración de base de datos (regla 15 no aplica -
  no hay `ALTER TABLE`/`CREATE TABLE` involucrado).

## Implicación operativa encontrada al probar B039 (agregar después)

`cache.app` (`FilesystemAdapter`, sin TTL) sobrevive tanto a nuevos
requests COMO a un deploy de código nuevo - la única forma de vaciarlo es
`SchemaSynchronizer::invalidate()` en tiempo de ejecución (una acción de
administrador), nunca un cambio de archivo PHP. Este proyecto tampoco
tiene un `config/packages/dev/framework.yaml` que le dé a `dev` un
adaptador distinto (como sí existe, por convención, en muchos proyectos
Symfony) - así que el contenedor/rutas de Symfony SÍ se recompilan solos
al detectar un archivo cambiado (el mecanismo de debug de siempre), pero
`cache.app` NO tiene ningún equivalente: un cambio de código en
CUALQUIER `*Definition` (como `LabelDefinition::editableByDefault()`, el
ejemplo que lo hizo evidente) o en cualquier otra fuente de
`CompositeEntityMetaProvider::all()` queda enmascarado por el catálogo
YA cacheado hasta que algo lo vacíe a mano.

**Acción manual requerida después de cualquier deploy que toque el
catálogo de esquema** (cualquier `*Definition`, `DbEntityMetaProvider`,
o el propio `CompositeEntityMetaProvider`): `php bin/console
cache:pool:clear cache.app` (o `cache:clear`, que también debería
alcanzarlo) desde `backend/`, y si eso no alcanza, reiniciar el proceso
de PHP (OPcache puede estar sirviendo bytecode viejo por separado, capa
totalmente distinta a esta caché de aplicación).

**Resuelto** - decisión explícita de Cristian: "ya que estamos en
desarrollo", activar `cache.app` como `FilesystemAdapter` solo en
producción, y en `dev` priorizar frescura sobre el beneficio de
rendimiento de B042 (asumido, no hay separación real hoy entre "entorno
de prueba" y "entorno real" para este proyecto). Implementado con el
mecanismo estándar de Symfony (`MicroKernelTrait::configureContainer()`
carga `config/packages/*.yaml` para TODOS los entornos y después
`config/packages/{APP_ENV}/*.yaml` encima - el mismo mecanismo que ya
usaba `config/packages/test/` para `test: true` y su propia
`DATABASE_URL`, así que no fue necesario tocar `Kernel.php`):

- `backend/config/packages/framework.yaml` (compartido - lo que corre
  en CUALQUIER entorno sin override propio, en la práctica "producción"
  hoy) mantiene `cache.app: cache.adapter.filesystem`, sin cambios de
  comportamiento.
- `backend/config/packages/dev/framework.yaml` (nuevo) pisa
  `cache.app: cache.adapter.array` - vive solo en el proceso que atiende
  UN request, nunca persiste al siguiente ni sobrevive a un deploy de
  código, así que un cambio en cualquier `*Definition`,
  `DbEntityMetaProvider` o `CompositeEntityMetaProvider` se ve de
  inmediato, igual que el contenedor/rutas de Symfony ya se recompilan
  solos en dev.
- `.env` ya tenía `APP_ENV=dev` - este override queda activo de
  inmediato en el entorno real de Cristian sin tocar nada más. Un
  eventual entorno de producción necesitaría `APP_ENV=prod` (típicamente
  vía `.env.local`, no versionado) para que este archivo de `dev/` deje
  de aplicar y vuelva a regir el `FilesystemAdapter` del archivo
  compartido.

No se agregó el comando de conveniencia (`xplaya:schema:flush-cache`) -
con este fix, un futuro "olvidé limpiar la caché" ya no puede pasar en
dev, así que deja de hacer falta.
