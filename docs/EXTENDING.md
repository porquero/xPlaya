# EXTENDING — cómo extender xPlaya sin leer su código

> **Commit base:** `0176ad6` (rama `master`). Esta guía describe el código de ese commit. Si la base avanzó, verifica con `git log 0176ad6..HEAD -- packages/xplaya-core/src` antes de fiarte de un detalle.
>
> **Convención:** lo que no aparece en un DocBlock ni en un archivo de configuración, y que deduje leyendo el código, va marcado _(inferido)_. Lo no marcado sale de un DocBlock, de `CLAUDE.md` o de un archivo de configuración citado.

Está escrita para un agente (o una persona) que implementa requerimientos en un proyecto que **extiende** esta base y no tiene el código fuente a mano. Se lee con tres archivos más:

- `docs/CODEMAP.md`: índice de clases, interfaces y enums con archivo y línea.
- `.claude/skills/`: recetas paso a paso (entidad, campo, endpoint, permiso, comportamiento al crear/editar).
- `docs/plantilla-CLAUDE-extensor.md`: el `CLAUDE.md` que el proyecto extensor debe tener.

## 1. Qué es

Un motor de CRM sobre **Symfony 7.4 LTS**, sin ORM (Doctrine DBAL/PDO), con un sistema de permisos granular por rol × entidad × acción × alcance. Se despliega **una instancia por cliente**. Se compone de dos piezas:

| Pieza | Ruta | Paquete Composer | Qué es |
|---|---|---|---|
| Motor | `packages/xplaya-core/` | `playa/xplaya-core` (`type: symfony-bundle`) | Todo el comportamiento. Nunca se edita por cliente. |
| App | `backend/` | `playa/xplaya-app` | Kernel, configuración y la carpeta `backend/src/Custom/` (código del cliente). |

**Lo propio de cada cliente vive solo en `backend/src/Custom/`.** El núcleo no puede depender de él, y eso lo verifica `deptrac.yaml` en cada build.

## 2. Arquitectura por capas

Todas las capas del núcleo están en `packages/xplaya-core/src/`. La columna "puede importar" sale de `deptrac.yaml`.

| Capa | Qué contiene | Puede importar |
|---|---|---|
| `Access/` | El motor de permisos y de acceso a datos (`DataAccess`, `ScopeResolver`, `FieldSecurity`), el vocabulario (`Meta`, `Permission`, `Query`, `Exception`) y los contratos (`Contract/`). PHP puro. | nada más |
| `Schema/` | De dónde salen las definiciones de entidad: clases en código (`EntityRegistry`) y filas en la base (`DbEntityMetaProvider`), unidas por `CompositeEntityMetaProvider`. | `Access` |
| `Admin/` | Cambios de esquema y de permisos: `SchemaSynchronizer` (crear entidad, agregar campo…), `PermissionAdministrator`, `MenuAdministrator`, Setup IA. | `Access`, `Schema` |
| `Infrastructure/` | Todo el SQL y los recursos de Symfony (Messenger, Lock, fórmulas). | `Access` |
| `Security/` | Autenticación humana (sesión) y de servicio (token). `UserContextFactory`. | `Access` |
| `Http/` | Controladores invocables, vistas Twig, listeners, menú. | `Access`, `Security`, `Admin` |
| `Command/` | Comandos de consola `xplaya:*`. | `Access`, `Security`, `Admin` |
| `DependencyInjection/` | Registro del bundle y `ConnectionIsolationPass`. | todas |
| **`Custom` (`backend/src/Custom/`)** | Código del cliente. | **`Access`, `Schema`, `Security`** |

Consecuencias para quien extiende:

- Desde `Custom` **no puedes importar `Admin`, `Http`, `Infrastructure` ni `Command`**. Si necesitas crear una entidad o un campo, se hace por consola o por la pantalla de administración, no llamando a `SchemaSynchronizer` desde tu código.
- Solo `Security/`, `Http/`, `Infrastructure/` y `Command/` pueden importar símbolos de Symfony dentro del núcleo (regla 13). `Custom` queda fuera de esa regla; no hay una regla escrita que la limite _(inferido)_.

## 3. Flujo de una petición

### 3.1 Petición humana (navegador)

1. El firewall `main` (`backend/config/packages/security.yaml`) autentica por formulario y sesión, con CSRF. El proveedor es `HumanUserProvider`.
2. Symfony enruta a un controlador invocable de `Http/Controller/`. Las rutas se importan desde `backend/config/routes.yaml` por atributo `#[Route]`.
3. `access_control` está vacío: la protección se declara **en cada controlador** con `#[IsGranted('IS_AUTHENTICATED_FULLY')]` o `#[IsGranted('ROLE_ADMIN')]`. Los controladores de pantalla del núcleo lo hacen (62 de 68; las excepciones son el login y los 5 de la API). Un controlador tuyo sin ese atributo queda abierto.
4. El controlador obtiene el actor con `UserContextFactory::fromToken(TokenStorage::getToken())`.
5. Lee y escribe **solo** a través de `DataAccessInterface`.
6. Renderiza una plantilla Twig del namespace `@XplayaCore/…` (`packages/xplaya-core/src/Resources/views/`).

### 3.2 Petición de API (token)

1. Las rutas bajo `/api/` pasan por el firewall `api`: sin estado, `access_token` con `ApiTokenHandler`. El token es de una credencial de servicio (`user_type = 'service'`), creada con `xplaya:api-credential:create`.
2. Rutas del motor: `GET|POST /api/entities/{type}` y `GET|PATCH|DELETE /api/entities/{type}/{id}`.
3. Mismo paso 4 y 5 de arriba.
4. Los 5 controladores de la API del núcleo no llevan `#[IsGranted]`; dependen de que `UserContextFactory::fromToken()` falle si no hay un usuario del motor autenticado _(inferido)_. Un endpoint propio bajo `/api/` debe declarar `#[IsGranted('IS_AUTHENTICATED_FULLY')]`.
5. `ApiExceptionListener` (solo en rutas `/api/`) traduce las excepciones de acceso a JSON: `AccessDeniedException` → 403, `UnknownEntityException` → 404, `FieldNotAllowed`/`AssignmentNotAllowed`/`TeamOutOfScope`/`Formula`/`InvalidFieldFormat`/`InvalidEnumValue`/`RequiredFieldMissing` → 422, `JsonException` → 400, `InvalidArgumentException` → 422. Cualquier otra excepción no se captura.

### 3.3 Dentro de `DataAccess`

- **Leer (`find`/`list`)**: obtiene el `EntityMeta` → resuelve el alcance del actor con `ScopeResolver` (si no hay acceso lanza `AccessDeniedException`) → consulta con el predicado `WHERE` de alcance → enmascara campos **por fila**, usando solo los roles que dan acceso a esa fila.
- **Crear (`create`)**: alcance → mapea y valida el payload con `RowMapper` contra los campos editables → completa `id`, `createdById`, `modifiedById` y `assignedUserId` → resuelve equipos → aplica la fórmula de la entidad → inserta en una transacción.
- **Actualizar / borrar**: mismos controles; el borrado es lógico (`deleted = 1`).
- **Garantía estructural**: `ConnectionIsolationPass` hace fallar la compilación del contenedor si un servicio propio (`Xplaya\…`, `App\…` o con id `xplaya.*`) recibe la conexión o el PDO sin estar en su lista blanca. Un servicio tuyo en `Custom` **no puede** inyectar la conexión.

### 3.4 De dónde sale el `EntityMeta`

`EntityMetaProviderInterface` se resuelve con `CompositeEntityMetaProvider`, que une:

1. Las entidades **en código** (subclases de `EntityDefinition` registradas como servicio: hoy `User`, `Team`, `Role`, `Task`, `Label`).
2. Las entidades **en base** (`xplaya_entity_definition`/`field_definition`, administradas con el Entity Manager), incluidas `Account` y `Contact`.

Más relaciones, fórmulas y los cuatro layouts guardados. Todo el catálogo se guarda en `cache.app`; `invalidate()` lo vacía y lo llama `SchemaSynchronizer` tras cada cambio de esquema. En `dev` y `test` esa caché es en memoria; en producción es de archivos y **un despliegue de código no la vacía**: ejecuta `php bin/console cache:clear`.

## 4. API pública (`@api`)

Solo lo marcado `@api` en el código es contrato. Lo demás puede cambiar sin aviso. Lista completa con archivo y línea en `docs/CODEMAP.md` §1.

### 4.1 Contratos que se inyectan

| Contrato | Para qué |
|---|---|
| `DataAccessInterface` | **Todo** acceso a datos. `find`, `list`, `create`, `update`, `delete`, `relate`, `searchLabel`, `attachManyToMany`/`detachManyToMany`, y los chequeos de UI `editableFieldNames`, `creatableFieldNames`, `canEditAny`, `canDeleteAny`, `isDeletable`. Todos reciben el `UserContext`. |
| `EntityMetaProviderInterface` | `get($type)`, `has($type)`, `all()`, `invalidate()`. Metadatos de entidades. |
| `DataPrivacyInterface` | `viewPersonalData()` y `anonymizePersonalData()`. Exigen el permiso global `dataPrivacy`. |
| `LabelResolverInterface` | `resolve($key, $locale, $fallbackLocale, $default)`. Etiquetas con idioma. |
| `UserContextFactory` (clase) | `fromToken($token): UserContext`. Es el único puente entre la identidad de Symfony y la del motor. |

### 4.2 Vocabulario que aparece en esas firmas

- **Actor:** `UserContext(userId, roleIds, teamIds, userType)`. Se arma una vez y se pasa a mano; nunca es ambiente.
- **Consulta:** `QueryCriteria(filters, orderBy, limit = 50, offset = 0, search)` y `ResultCollection(rows, total)`. Los filtros son igualdad simple.
- **Metadatos:** `EntityMeta`, `FieldDefinition`, `FieldType`, `FieldVisibility`, `FieldFormat`, `LinkTemplate`, `DatePrecision`, `FieldEnumOption`, `RelationDefinition`, `RelationType`, `Layout`, `DetailLayout`, `DetailLayoutRow`, `DetailLayoutCell`.
- **Permisos:** `Action` (`create|read|edit|delete`), `AccessLevel` (`no|own|team|all`), `UserType` (`regular|service`), `GlobalPermission`.
- **Excepciones:** `AccessException` y sus subclases (se capturan por la base).
- **Extensión:** `EntityDefinition` (clase base abstracta para definir una entidad en código: `name()`, `table()`, `fields()`, `supportsOwnScope()`, `supportsTeamScope()`, `layout()`; opcionales `relations()`, `searchFields()`, `editableByDefault()`).

### 4.3 Ejemplo mínimo: leer datos desde código propio

```php
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;

final class AccountSearch
{
    public function __construct(private readonly DataAccessInterface $dataAccess) {}

    /** @return array<int, array<string, mixed>> */
    public function byText(string $text, UserContext $actor): array
    {
        $result = $this->dataAccess->list('Account', new QueryCriteria(search: $text, limit: 20), $actor);

        return $result->rows; // ya sin los campos que $actor no puede leer
    }
}
```

## 5. Puntos de extensión

| Quiero… | Cómo | Receta |
|---|---|---|
| Una entidad nueva | `xplaya:schema:create-entity` o `/admin/schema/entities` | `crear-entidad` |
| Un campo nuevo | `xplaya:schema:add-field` o `/admin/schema/entities/{Entidad}` | `agregar-campo` |
| Un endpoint propio | Controlador invocable en `backend/src/Custom/`, más una importación de rutas | `agregar-endpoint` |
| Dar permisos a un rol | `/admin/permissions` | `configurar-permiso` |
| Reaccionar al crear/editar/borrar | Decorar `DataAccessInterface`, o una fórmula | `comportamiento-al-guardar` |

**El bundle `Custom`.** `backend/config/bundles.php` registra `App\Custom\CustomBundle`. Su `services.yaml` registra todo `App\Custom\` con `autowire` y `autoconfigure` (excepto `CustomBundle.php`, `DependencyInjection/` y `Resources/`). Por tanto, una clase nueva en `backend/src/Custom/` ya es un servicio; no hay que declararla. Una subclase de `EntityDefinition` se etiqueta sola como `xplaya.entity`.

**Rutas.** `backend/config/routes.yaml` solo importa los controladores del núcleo. Los de `Custom` necesitan su propio bloque de importación (ver la receta `agregar-endpoint`).

**Decorar.** El mecanismo previsto para cambiar comportamiento es decorar la interfaz en `Custom/Resources/config/services.yaml` (`decorates:` + `arguments: ['@.inner']`). Es el único punto de intercepción: el núcleo no despacha eventos de dominio.

## 6. Convenciones y restricciones no negociables

Resumen de las reglas de `CLAUDE.md` del repositorio base; el número entre paréntesis es el de allí. Si una regla admite dos lecturas, **pregunta**: la política de producto la fija el dueño del proyecto.

1. **Todo acceso a datos pasa por `DataAccess`** (regla 1). Ningún servicio construye SQL de negocio. Lo hace cumplir `ConnectionIsolationPass`.
2. **El enmascarado de campos se calcula solo sobre los roles que dan acceso a esa fila** (regla 2), nunca sobre todos los del actor.
3. **Varios roles se combinan por unión de predicados** (regla 3), no por "el nivel más alto".
4. **"Sin establecer" difiere a lo que lo contiene; si nada lo contiene, deniega** (regla 4). Para quitar un permiso hay que quitarlo en **todos** los roles del usuario.
5. **`isPersonalData` no es un permiso** (regla 5). Nunca decide accesos.
6. **Nombres:** camelCase para el nombre lógico, snake_case para la columna (regla 6). La traducción vive solo en `EntityMeta::columnFor()`/`logicalNameFor()`. No escribas un nombre de columna a mano fuera de `Infrastructure/`.
7. **Nada del núcleo depende de `Custom`** (regla 7). Una sola dirección.
8. **Sin llaves foráneas** en el esquema (regla 8). La integridad la hace la capa de acceso.
9. **Borrado lógico** (`deleted = 1`), nunca `DELETE` (regla 9). Un nombre de campo borrado no se puede reutilizar en la misma entidad.
10. **El motor solo ve `EntityMeta`** (regla 10): `EntityDefinition::toMeta()` es el único puente y es `final`.
11. **El nombre lógico y el tipo de un campo son inmutables** (regla 11). Un cambio de tipo se hace por *expand and contract* (`xplaya:schema:change-field-type`).
12. **Toda tabla se nombra con `TableNaming::physical()`** (regla 12). El prefijo (`xplaya_` por defecto) se decide al instalar y no se cambia. Incluye las tablas puente de las relaciones.
13. **Solo `Security/`, `Http/`, `Infrastructure/` y `Command/` importan símbolos de Symfony** (regla 13).
14. **Ningún comentario, mensaje de excepción ni texto de interfaz cita `docs/NN`** (regla 14). La trazabilidad vive en `docs/`, `CLAUDE.md` y `ESTADO.md`.
15. **Todo cambio de esquema físico** (`ALTER TABLE`, `CREATE TABLE`, backfill) se guarda como un `.sql` propio en `database/migraciones/` (regla 15), con el número y nombre de su `docs/NN`; `database/schema.sql` se actualiza con la forma final. Estos `.sql` casi nunca son idempotentes: dilo en un comentario.

**Idiomas** (sección "Idiomas" de `CLAUDE.md`): código, tablas, columnas, clases y comentarios de código en inglés; documentación en español. El texto de interfaz va en español con tuteo y sale de etiquetas (`xplaya_label`), no escrito en la plantilla.

## 7. Qué no existe (no lo inventes)

- **Eventos de dominio / hooks de ciclo de vida.** No hay nada que se dispare al crear, editar o borrar. Se decora `DataAccessInterface`.
- **Un comando de consola para permisos.** Se administran en `/admin/permissions` o con SQL sobre `role_permission` (ver la receta).
- **Nuevos permisos globales.** `GlobalPermission` es un enum del núcleo; agregar un valor exige editar el núcleo, lo cual no se hace por cliente.
- **API HTTP para administrar el esquema.** La API `/api/entities/...` es solo de datos; el esquema se administra por consola y por la interfaz web.
- **Reactivar algo borrado** (entidad, campo o relación).
- **Self-relation Muchos a Muchos** de una entidad consigo misma: la tabla puente colisiona de columna.

## 8. Comandos de consola

`php bin/console …` desde `backend/`:

| Comando | Para qué |
|---|---|
| `xplaya:schema:create-entity <name> <table>` | Crea una entidad (tabla, catálogo, campos `name`/`detail`, etiquetas, permisos por defecto, ítem de menú). |
| `xplaya:schema:add-field <entity> <field> <column> <type>` | Agrega un campo. |
| `xplaya:schema:change-field-type`, `…:job-status`, `…:contract-field-type` | Cambio de tipo en tres pasos. |
| `xplaya:api-credential:create` | Crea una credencial de servicio para la API. |
| `xplaya:user:set-password`, `xplaya:user:set-admin` | Contraseña y privilegio de administración de un usuario. |
| `xplaya:migrate` (`--status`, `--baseline[=ARCHIVO]`, `-n`) | Aplica en orden los `.sql` de `database/migraciones/` que la base aún no tiene. En una base existente, `--baseline` una sola vez antes de la primera ejecución (verifica que la base tenga lo que marca; `--force` lo salta). Sin rollback: ver `docs/128`. |
| `xplaya:help:import <archivo.yaml>` (`--dry-run`) | Carga la ayuda contextual desde un archivo semilla. |

## 9. Cómo verificar un cambio

Desde `backend/`:

```
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration
backend/vendor/bin/deptrac analyse --config-file=deptrac.yaml    # desde la raíz del repositorio
```

Los tests de integración recrean las tablas de `xplaya_test`. Si cambias el constructor de un servicio, borra `backend/var/cache/test`.

## 10. Para modificar esta documentación

`CODEMAP.md` se genera a partir de los DocBlocks y de las líneas de declaración: regenerarlo, no editarlo a mano. Si agregas una clase pública, marca su DocBlock con `@api` y actualiza el mapa.
