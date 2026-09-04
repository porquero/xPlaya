# 13. Autenticación humana y arquitectura de UI

## 1. La pregunta que destrabó esto

Con `DataAccess`, el motor de permisos y la API de servicio (docs/12) ya
funcionando, Cristian preguntó directamente: *"Ya quiero pasar al UI ¿Qué lo
estaría impidiendo?"*. La respuesta tenía dos partes, ninguna técnica en el
sentido de "falta escribir código difícil":

1. **No existía ningún mecanismo para que una persona inicie sesión.** El
   firewall `main` de `security.yaml` era un placeholder (`in_memory: null`)
   dejado a propósito en docs/12 §5, que decía "autenticación humana:
   deliberadamente diferida... hasta que haya una UI real" — circular, porque
   una UI real necesita autenticación humana para existir.
2. **La arquitectura de frontend nunca se decidió después del pivot a
   Symfony.** `docs/01` (Fase 1, pre-Symfony) hablaba de una SPA Vue 3 +
   Tailwind; `README.md` todavía la mencionaba; pero `frontend/core/` y
   `frontend/custom/` seguían vacíos y docs/07 (la migración a Symfony) nunca
   volvió sobre el tema.

Las dos decisiones de abajo son de Cristian, no defaults míos.

## 2. Decisión 1: Symfony renderiza las vistas (Twig), no una SPA

Opciones planteadas: SPA separada (Vue 3 + Tailwind) vs. Symfony
renderizando Twig directamente vs. postergar la decisión. Cristian eligió
**Symfony + Twig**: un monolito, sin API JSON intermedia para las pantallas
humanas, sin CORS, con sesión de servidor en vez de un token manejado por el
cliente.

Esto no reemplaza la API de docs/12 — esa sigue existiendo para
integraciones máquina-a-máquina (firewall `api`, stateless, bearer token).
Son dos superficies distintas sobre el mismo motor: una persona que usa la
UI nunca toca `/api/`, y un sistema externo que usa `/api/` nunca ve una
cookie de sesión. `security.yaml` los declara como dos firewalls
independientes que no se tocan entre sí — ver §4.

## 3. Decisión 2: alcance de esta pasada — solo login

Con la arquitectura decidida, quedaba elegir cuánto construir ahora. Opciones:
solo login (login/logout, sesión, un dashboard de bienvenida vacío) vs. login
+ una pantalla de negocio de prueba vs. login + CRUD genérico dirigido por
`EntityMeta`. Cristian eligió **solo login**, explícitamente: *"Auth humana
completa: login/logout, sesión, un dashboard vacío de bienvenida. Nada de
pantallas de negocio todavía."*

Fuera de alcance a propósito en esta pasada (no faltan por descuido):

- Cualquier pantalla de negocio o CRUD sobre entidades.
- Gestión de usuarios desde una UI (alta, edición, asignación de roles/equipos)
  — la única forma de fijar una contraseña sigue siendo la consola, ver §6.
- Un sistema de diseño o Tailwind — el HTML/CSS de `login.html.twig` y
  `dashboard/index.html.twig` es inline y deliberadamente mínimo.
- Resolución de i18n para texto de UI (botones, labels, mensajes de error).
  El mecanismo de `Resources/i18n/` (`{locale}/{Entity}.json`) está acotado a
  etiquetas de entidad/campo — su propio README dice explícitamente que no
  hay lógica de resolución todavía. Inventar un resolver de strings de UI
  sin que se pida es exactamente el tipo de trabajo no solicitado que este
  documento evita: el texto de las plantillas está en español, escrito a
  mano, directamente en el `.twig`.

## 4. Cómo conviven los dos firewalls

```yaml
security:
    firewalls:
        api:
            pattern: ^/api/
            stateless: true
            access_token:
                token_handler: Xplaya\Core\Security\ServiceCredential\ApiTokenHandler
        main:
            lazy: true
            provider: xplaya_human_users
            form_login: { ... }
            logout: { ... }
```

`api` no cambió: sigue siendo stateless, sigue resolviendo cada request de
nuevo contra `ApiTokenHandler` (docs/12 §3). `main` es su opuesto a
propósito: con sesión, con formulario, con cookie. Ninguno de los dos
"aprende" del otro — no hay lógica compartida más allá de converger en
`XplayaUserInterface` → `UserContextFactory::fromToken()` → `UserContext`,
que es exactamente el punto: el motor de permisos no sabe ni le importa
cómo llegó el actor, solo quién es.

## 5. Por qué `HumanUserGatewayInterface` tiene dos métodos de búsqueda

```php
interface HumanUserGatewayInterface
{
    public function findActiveByEmail(string $email): ?array;
    public function findIdByEmail(string $email): ?string;
    public function findRoleIds(string $userId): array;
    public function updatePasswordHash(string $userId, string $passwordHash): void;
}
```

`findActiveByEmail()` es para el login: exige un usuario activo, no
eliminado, **con contraseña ya fijada** — la misma convención que
`ServiceCredentialGateway::findActiveBySelector()` ya usaba para
credenciales de servicio (docs/12), por la misma razón: un usuario sin
contraseña debe fallar el login exactamente igual que uno que no existe, o
se filtra por timing/mensaje de error qué emails están registrados.

`findIdByEmail()` es para provisión: encuentra al usuario **precisamente
porque** no tiene contraseña todavía, ignorando `password_hash` e
`is_active`. Si se colapsaran en un solo método con la semántica de login,
sería imposible fijar la PRIMERA contraseña de cualquier usuario sembrado
(`seed_demo.sql` crea usuarios con `password_hash = NULL`): la propia
operación que debería crearla la trataría como "no existe".

## 6. El mismo `password_hash`, dos algoritmos distintos

`xplaya_user.password_hash` es una sola columna física para dos cosas
distintas, distinguidas por `user_type`:

- `user_type = 'service'`: un hash rápido SHA-256 de un verificador
  (selector+verificador, docs/12 §2) — se puede permitir rápido porque el
  selector ya reduce la búsqueda a una fila.
- `user_type = 'regular'`: un hash lento real (bcrypt/argon2 vía
  `password_hashers: { XplayaUser::class: 'auto' }` en `security.yaml`) —
  tiene que ser lento porque el email es público y adivinable.

`HumanUserGateway` siempre filtra `WHERE user_type = 'regular'`;
`ServiceCredentialGateway` siempre filtra `WHERE user_type = 'service'`. Ni
una consulta ni la otra ven filas del tipo contrario.

Sin UI de gestión de usuarios (fuera de alcance, §3), la única forma de
fijar una contraseña es el comando de consola:

```
bin/console xplaya:user:set-password camila.soto@example.com
```

Pide la contraseña dos veces (sin eco en pantalla), valida que coincidan y
llama a `HumanUserGatewayInterface::updatePasswordHash()` con el hash ya
calculado por `UserPasswordHasherInterface` — el mismo patrón de
`xplaya:api-credential:create` (docs/12 §6) aplicado al lado humano.

## 7. `teamIds` reales, no `[]` — el bug silencioso que no se cometió

`ServiceCredentialUser::getXplayaTeamIds()` devuelve `[]` a propósito: una
credencial de servicio no tiene pertenencia a equipo con sentido de negocio.
Copiar ese mismo `[]` para `XplayaUser` habría sido el error obvio de
"seguir el patrón sin pensarlo" — y habría sido un bug silencioso, no un
error que falla ruidosamente: **todo actor humano con un rol de alcance
`team` quedaría permanentemente sin acceso a los registros de su equipo**,
sin ninguna excepción ni mensaje que lo delate.

`HumanUserProvider` evita esto reutilizando
`PermissionGatewayInterface::findUserTeamIds()`, que ya existe (se agregó
para la lógica de permisos de asignación, docs/09) y ya es la fuente única
del motor para "equipos a los que pertenece un USUARIO" (a diferencia de
`findRecordTeamIds()`, equipos a los que está asignado un REGISTRO). No se
escribió una segunda consulta en `HumanUserGateway` — se inyectó
`PermissionGatewayInterface` en `HumanUserProvider`, que ya vive en
`Security/` y ya puede depender de `Access/` (la única dirección que
permite la regla 13 de `CLAUDE.md`).

## 8. Namespace de Twig registrado a mano, no por auto-discovery

`packages/xplaya-core` es un bundle (`XplayaCoreBundle extends Bundle`) con
`Resources/views/` bajo su `src/`. Symfony tiene una convención histórica de
auto-registrar `Resources/views` de un bundle como `@NombreDelBundle`, pero
esa convención depende de la versión y de configuración que no pude
verificar por ejecución (no hay PHP en el entorno donde se escribió esto,
ver docs/06). En vez de confiar en comportamiento no verificado, se registró
explícitamente en `backend/config/packages/twig.yaml`:

```yaml
twig:
    paths:
        '%kernel.project_dir%/vendor/playa/xplaya-core/src/Resources/views': XplayaCore
```

La ruta física no es `packages/xplaya-core/src/...` (el código fuente) sino
`vendor/playa/xplaya-core/src/...` — porque `backend/composer.json` declara
`xplaya-core` como un *path repository*, y Composer lo materializa bajo
`backend/vendor/`. Esto no es una suposición: `backend/config/routes.yaml`
ya apuntaba a `../vendor/playa/xplaya-core/src/Http/Controller/` para las
rutas de la API (docs/12), y funciona — la ruta de Twig sigue exactamente el
mismo patrón ya verificado en la práctica.

Los controladores (`LoginController`, `DashboardController`) renderizan con
`$this->twig->render('@XplayaCore/security/login.html.twig', [...])` — el
prefijo `@XplayaCore` es el que este `paths:` registra.

## 9. Por qué no hay un `access_control` global

Una alternativa a gatear `DashboardController` con
`#[IsGranted('IS_AUTHENTICATED_FULLY')]` habría sido un
`access_control: [{ path: ^/, roles: IS_AUTHENTICATED_FULLY }]` que proteja
todo el monolito de una vez. Se descartó porque no se pudo verificar por
ejecución si esa regla, escrita por patrón de URL, también terminaría
aplicando (incorrectamente) al firewall `api` — `access_control` matchea por
regex de path, no por firewall, y esa interacción no era algo que pudiera
confirmar leyendo código nada más. La alternativa más explícita y más fácil
de verificar por lectura fue gatear el único controlador humano que existe
hoy con el atributo, y dejar `access_control: []` vacío. Cuando exista más
de una pantalla detrás de login, vale la pena revisar si conviene una regla
global — no antes.

## 10. Logout: una ruta sin controlador

```yaml
# routes.yaml
xplaya_logout:
    path: /logout
```

Sin `controller:`. No es un descuido: `security.yaml`'s `logout.path`
apunta a un nombre de ruta, y `LogoutListener` intercepta la request en
`KernelEvents::REQUEST` — antes de que el kernel intente resolver un
controlador para ella. Es el patrón documentado de Symfony para logout, no
una construcción propia.

## 11. CSRF en el formulario de login

`enable_csrf: true` + `csrf_token_id: authenticate` en el `form_login` de
`security.yaml`, con el campo correspondiente en la plantilla:

```twig
<input type="hidden" name="_csrf_token" value="{{ csrf_token('authenticate') }}">
```

Requiere `symfony/security-csrf`, agregado a `backend/composer.json`. Se
trató como un requisito de seguridad real a no dejar implícito, no como un
default a asumir.

## 12. Qué falta correr para que esto funcione

Ninguno de estos comandos se pudo correr desde donde se escribió esto (no
hay PHP/Composer en ese entorno, ver docs/06). Desde `backend/`:

```
composer require symfony/twig-bundle symfony/security-csrf
composer update playa/xplaya-core   # trae symfony/password-hasher y twig/twig
bin/console xplaya:user:set-password camila.soto@example.com
vendor/bin/phpunit
```

Y verificar manualmente el flujo real visitando `/login` en el navegador.

## 12.1. CSS/JS con AssetMapper, no Tailwind ni un bundle de build

Con el login funcionando, apareció el problema que era de esperar: cada
plantilla repetía su propio `<style>` inline. Antes de que hubiera una
tercera pantalla y la duplicación se volviera dolor real, se resolvieron
dos cosas — decisión de Cristian, no default mío:

1. Un layout Twig compartido: `Resources/views/base.html.twig` con los
   bloques `title` y `body`; `security/login.html.twig` y
   `dashboard/index.html.twig` ahora lo extienden (`{% extends
   '@XplayaCore/base.html.twig' %}`) en vez de repetir el `<!DOCTYPE>`
   completo cada uno.
2. CSS/JS reales, servidos por **AssetMapper** — el mecanismo nativo de
   Symfony (desde 6.3) para servir `assets/` tal cual, sin build step,
   sin webpack, sin Node. Opciones planteadas: AssetMapper vs. que
   CSS/JS vivan junto a los Twig del motor en
   `Resources/public/` del bundle (patrón clásico de bundle público +
   `assets:install`) vs. no tocar nada todavía y dejar el CSS inline en
   el único layout compartido. Cristian eligió AssetMapper.

Con eso, los archivos son de esta instancia (`backend/assets/`), no del
motor — a diferencia de las vistas Twig, que sí viven en
`packages/xplaya-core` (§8). Si en el futuro hay más de un cliente
compartiendo el mismo look and feel, ese es el momento de mover CSS/JS a
`Resources/public/` del motor, como ya se hizo con las vistas — no
antes.

```
backend/
  importmap.php       # entrypoints; hoy solo 'app' -> assets/app.js
  assets/
    app.js            # import './styles/app.css'; nada más por ahora
    styles/app.css
  config/packages/asset_mapper.yaml
```

`base.html.twig` llama a `{{ importmap('app') }}` en el `<head>`, que
genera el `<script type="importmap">` y el `<link>` del CSS importado
desde `app.js` — sin tocar nada más, `import './styles/app.css'` dentro
de `app.js` es lo que basta para que AssetMapper lo detecte y lo linkee.
En modo `dev` (`APP_ENV=dev`, el actual) AssetMapper sirve los archivos
directo desde `assets/` sin compilar nada; `bin/console asset-map:compile`
solo hace falta para producción, y no se corrió porque no hace falta
todavía.

Requiere `symfony/asset-mapper` en `backend/composer.json` (trae
`symfony/asset` transitivamente). Sigue sin haber sistema de diseño ni
Tailwind — eso sigue fuera de alcance (§3) — esto es solo dónde vive el
CSS/JS que ya existía, no una decisión visual nueva.

## 13. Lo que sigue sin resolver

- Gestión de usuarios desde una UI (alta, roles, equipos) — sigue siendo
  solo consola.
- Rotación/expiración de contraseña, rate limiting de login, "olvidé mi
  contraseña" — nada de esto se pidió ni se construyó.
- Un test de integración (`WebTestCase`) que ejercite el flujo completo
  (POST de credenciales, sesión autenticada, `/` renderiza, `/logout` la
  limpia) — pendiente, necesitaría confirmar si `symfony/browser-kit` y
  `symfony/css-selector` ya están disponibles o hay que agregarlos a
  `require-dev`.
- Toda pantalla de negocio real y el Entity Manager dinámico — ver
  `CLAUDE.md` § Falta.
