---
title: Autenticación y capa HTTP/API — la puerta de entrada al motor
fecha: 2026-09-02
estado: diseño; sin implementar
---

# 1. Qué es esto y qué no es

Hasta acá xPlaya es una librería PHP correcta y probada, pero nada externo puede hablarle: no hay puerta de entrada. Este documento diseña esa puerta.

Una precisión de encuadre que conviene dejar escrita, porque cambia decisiones concretas más abajo: esto no es "la API que necesita Autofocus". Autofocus es el producto existente que hoy resuelve su backend contra EspoCRM y que en algún momento se conectará a xPlaya en lugar de eso — es el caso de uso final, no la aplicación que se construye en este repositorio. Lo que se diseña acá es la capa de entrada de xPlaya en general: quien la llame mañana puede ser Autofocus, puede ser otro cliente, puede eventualmente ser un panel propio de xPlaya. Diseñar pensando solo en lo que Autofocus necesita hoy produciría una API angosta a la medida de un llamador — el motor de permisos de abajo ya evitó ese error (docs/00, docs/07), no tiene sentido reintroducirlo en la puerta de entrada.

La secuencia sigue siendo la acordada: auth + API ahora, `SchemaSynchronizer` después (docs/10, diseñado, sin código), Entity Manager al final. La razón es de dependencia, no de orden arbitrario: `SchemaSynchronizer` convierte una fila `entity_definition` guardada en una tabla física, y el Entity Manager dinámico necesita que eso exista para materializar lo que arma. Auth + API no depende de ninguno de los dos — es la puerta hacia lo que ya está construido y verificado (`DataAccess`, el motor de permisos, seis entidades de prototipo).

# 2. Quién se autentica y cómo

`xplaya_user` ya tiene la columna que esto necesita: `user_type ENUM('regular','service')`, puesta ahí desde el esquema original (docs/02) antes incluso de que este documento existiera. Una credencial de servicio es una fila de `user` con `user_type = 'service'`, sin las particularidades de un humano — no inicia sesión, no tiene contraseña que recuerde, no aparece en un login. Los roles se le asignan exactamente como a un usuario regular, vía `user_role`: cero tablas nuevas, cero mecanismo de autorización paralelo. `ScopeResolver` y `FieldSecurity` no se enteran de que el actor es una credencial de servicio y no una persona — para el motor de permisos siempre fue así, un `UserContext` con roles.

Esto responde también una pregunta que no hacía falta hacer aparte: **la API no tiene su propio modelo de permisos.** Una credencial de servicio ve y toca exactamente lo que sus roles permiten, ni más ni menos que un usuario regular con esos mismos roles. Si Autofocus necesita acceso total, se le asigna un rol con `all` en todo; si mañana otro cliente solo necesita leer `Contact`, se le arma un rol angosto. La API hereda el motor, no lo reemplaza.

Lo que la fila de servicio necesita y un usuario regular (por ahora) no usa es el campo `password_hash` — reservado en el esquema original con el comentario "auth is not built in this phase", que ya no es cierto y hay que actualizar cuando esto se implemente. Ese campo pasa a guardar el hash del token de la credencial, no una contraseña humana, y por eso el nombre de columna queda un poco genérico para lo que realmente contiene: vale la pena anotarlo en el propio `schema.sql` para que quien lo lea dentro de un año no asuma bcrypt de una contraseña de login.

## Por qué no es un password_hash de verdad

`FieldVisibility::Internal` ya documenta, en su propio comentario, que `User.passwordHash` es territorio de "un futuro módulo de auth" y nunca sale por el CRUD genérico — este documento es ese módulo, y conviene no tratar el campo como si fuera una contraseña humana, porque no lo es y las reglas correctas son distintas:

Una contraseña humana tiene entropía baja (la elige una persona, se repite entre servicios, es adivinable) y por eso se hashea con algo deliberadamente lento — `password_hash()`/bcrypt/argon2 — para que probar candidatos sea caro. Un token de servicio es un valor aleatorio de alta entropía generado por el propio sistema (32 bytes de `random_bytes()`, por ejemplo): no hay diccionario de candidatos posible, así que hashearlo lento no compra nada y sí complica la única operación que hace falta, que es buscarlo. La técnica estándar (GitHub, Laravel Sanctum, la mayoría de esquemas de API keys) es dividir el token en **selector + verificador**: el token que se entrega es `sel_xxxxx.ver_yyyyy`; se guarda el selector en claro (o un hash rápido) para poder hacer `WHERE` indexado por él, y el verificador se guarda con un hash rápido pero no reversible (SHA-256 alcanza, porque la entropía la pone el generador, no una persona) y se compara con `hash_equals()` para evitar timing attacks. Sin este split, la única alternativa es traer todas las credenciales de servicio activas a memoria y comparar una por una — funciona con diez credenciales, es un mal augurio con mil.

# 3. Cómo entra en Symfony

Ahora que el motor tiene un token que resolver, el punto de entrada natural en Symfony 7.4 es un `AccessTokenHandlerInterface` sobre un firewall dedicado, `stateless` (nadie guarda sesión para una llamada servidor-a-servidor):

```yaml
# backend/config/packages/security.yaml
security:
    firewalls:
        api:
            pattern: ^/api/
            stateless: true
            access_token:
                token_handler: xplaya.security.api_token_handler
        main:
            lazy: true   # sin cambios: sigue sin proveedor humano, ver §5
```

El handler resuelve el selector, valida el verificador con `hash_equals()`, confirma `is_active = 1` y `deleted = 0`, y arma un `UserBadge` envolviendo un objeto nuevo — el primer implementador real de `XplayaUserInterface` que va a existir en el código, porque hoy solo está la interfaz y la fábrica que la consume (`UserContextFactory`), sin nadie que la implemente todavía. Ese objeto expone `getXplayaUserId()`, `getXplayaRoleIds()` (una consulta a `user_role`), `getXplayaTeamIds()` (vacío para una credencial de servicio: no tiene sentido de negocio) y `getXplayaUserType(): UserType::Service`.

De ahí en adelante no hay nada nuevo que escribir: Symfony envuelve ese `UserBadge` en un `TokenInterface`, `UserContextFactory::fromToken()` — ya construido, ya probado — lo convierte en `UserContext`, y `#[IsGranted]`/`denyAccessUnlessGranted()`/`XplayaVoter` — también ya construidos — deciden qué puede hacer. Toda la inversión de docs/07 en integrar con la seguridad nativa de Symfony se cobra acá: la API no necesita su propio sistema de autorización, hereda el que ya corre.

Un detalle de arquitectura que sí es nuevo: resolver el token contra `xplaya_user` es una consulta que ocurre **antes** de que exista un `UserContext` — no hay todavía quién sea el actor, así que no puede pasar por `DataAccess` (que exige un actor para todo). Es, necesariamente, una de las pocas excepciones documentadas en `ConnectionIsolationPass`: un servicio nuevo y angosto (`ApiTokenHandler` o una `ServiceCredentialGateway` dedicada, con una sola consulta fija) entra a la lista `ALLOWED` con su propia línea de justificación — exactamente el mecanismo que ese compilador pass previó para este caso, "un servicio que genuinamente pertenece al límite de persistencia".

# 4. La API: endpoint genérico vía `EntityMeta`

Un controlador, no uno por entidad — coherente con que `DataAccess` ya es agnóstico de qué entidad mueve:

```
GET    /api/entities/{type}              -> list()
GET    /api/entities/{type}/{id}         -> find()
POST   /api/entities/{type}              -> create()
PATCH  /api/entities/{type}/{id}         -> update()
DELETE /api/entities/{type}/{id}         -> delete()
```

Invocable, a la manera que docs/07 ya dejó decidida ("controladores propios", no API Platform — API Platform asume Doctrine ORM y trae su propia capa de serialización y de seguridad por campo, que duplicaría a `FieldSecurity`). `{type}` se resuelve contra `EntityRegistry`: si no es una entidad registrada, 404 antes de tocar nada más. El actor sale del `UserContext` que ya armó el firewall; el resto es `DataAccessInterface::find/list/create/update/delete`, sin lógica de negocio propia en el controlador.

La serialización de salida no necesita inventar reglas de visibilidad: `EntityMeta` ya las tiene. Un campo `FieldVisibility::Internal` (como `passwordHash`) nunca se serializa, sin que el controlador tenga que saber que ese campo existe — es la misma garantía que ya protege al CRUD interno, gratis para la API. Los campos `FieldVisibility::System` (`id`, `createdAt`, ...) siempre van; el resto pasa por `FieldSecurity` como pasaría en cualquier otro llamador.

Mapeo de errores, para no inventarlo por endpoint: una denegación del motor de permisos (`AccessDeniedException` vía `XplayaVoter`) es 403; una entidad o fila que `find()` resuelve a `null` es 404; una violación de tipo/campo inmutable/regla de `EntityDefinition` es 422 con el mensaje que ya trae la excepción del motor. Nada de esto es nuevo — es traducir excepciones que `DataAccess` ya lanza a códigos HTTP, no decidir de nuevo cuándo algo está prohibido.

# 5. Auth humana: deliberadamente diferida

`security.yaml` sigue sin proveedor de usuarios para el firewall `main`, y esto es a propósito, no una deuda: no hay UI todavía (README lo dice explícito: "fuera de alcance en esta fase"), y lo único que eventualmente va a necesitar que una persona inicie sesión es el Entity Manager — que viene después de `SchemaSynchronizer`. Construir sesión/cookie/proveedor de usuario ahora sería anticiparse a un requisito que todavía no existe, y el costo de no hacerlo es bajo: un firewall nuevo (`api`, con su propio `access_token`) convive sin fricción con el que se agregue después para humanos, porque Symfony soporta varios firewalls con mecanismos de autenticación distintos por diseño — no hay que tocar el de servicio para agregar el de sesión el día que haga falta.

# 6. Lo que este documento no resuelve

- **Alta de credenciales de servicio.** Sin UI, la única vía viable ahora es un comando de consola (`bin/console xplaya:api-credential:create`) que genera el token, lo muestra una sola vez y guarda selector+verificador. No está diseñado el detalle del comando.
- **Rotación y expiración.** El esquema tal como está no tiene columna para "vence el...", solo `is_active`. Si una credencial se compromete, hoy la única respuesta es desactivarla; rotación con solapamiento (token viejo y nuevo válidos un tiempo) no está pensada.
- **Paginación y filtros de `list()` sobre HTTP.** `DataAccess::list()` ya recibe un `QueryCriteria`; cómo se expresa eso en querystring (`?filter[status]=open&page=2`) es un diseño aparte, no trivial si se quiere que sea genérico para cualquier entidad.
- **Rate limiting.** Con un solo llamador conocido por instancia hoy no es urgente, pero una API pública de un motor que se piensa como producto probablemente lo necesite antes de tener un segundo cliente.
- **Versionado de la API.** `/api/entities/...` sin versión en la ruta asume que los cambios de forma van a ser aditivos. No va a ser cierto para siempre.
