---
title: Propuesta — xPlaya sobre Symfony
fecha: 2026-08-31
estado: APROBADA y ejecutada el 2026-08-31 — se eligieron las 4 recomendaciones (7.4 LTS, DBAL con la Connection encerrada, monorepo con path repository, controladores propios). La estructura resultante está en docs/01.
---

# 0. Lo primero: qué se pierde con el cambio

Casi nada, y esto no es optimismo — lo verifiqué. Un `grep` sobre todo `backend/core/` muestra que las únicas clases que importa son `Xplaya\*` y `PDO`. Cero dependencias de Slim, cero de Doctrine, cero de cualquier vendor. Eso significa que **el motor de permisos, las definiciones de entidad y el mapeo camelCase/snake_case se mueven a Symfony sin editar una línea**.

Concretamente, lo que se tira son dos paquetes: `slim/slim` y `slim/psr7`. `doctrine/dbal` y `phpunit` se quedan tal cual. Tu `composer install` no fue en vano: probó lo único que estaba realmente en duda — que tu WSL tiene PHP, Composer y red funcionando. De 41 paquetes instalados, 39 siguen siendo válidos.

# 1. Qué versión de Symfony, y por qué no la última

**Symfony 7.4 LTS**, no 8.1. Razón, atada directamente a tu modelo de despliegue una-instancia-por-cliente:

| | Symfony 8.1 | Symfony 7.4 LTS |
|---|---|---|
| PHP mínimo | 8.4 | 8.2 (el que ya declaras) |
| Corrección de bugs hasta | enero 2027 | noviembre 2028 |
| Parches de seguridad hasta | enero 2027 | noviembre 2029 |

Las versiones estándar de Symfony viven 8 meses. Con N instancias desplegadas, elegir la versión brillante significa actualizar todas las instancias tres veces al año, para siempre. La LTS te da tres años de tranquilidad y pide exactamente el PHP que ya tienes. Esta es la decisión aburrida y correcta.

# 2. La estructura: dos bundles — y, más importante, dos paquetes

El bundle de Symfony es la respuesta natural a tu separación core/custom. Pero un bundle por sí solo sigue siendo una carpeta: si `core/` y `custom/` viven en el mismo repositorio y el mismo `composer.json`, "core intocable" vuelve a ser disciplina, que es exactamente el modo de fallar que identificamos con Eloquent. La pieza que lo vuelve estructural es hacer que **el límite del bundle sea también el límite del paquete Composer**:

```
xplaya-core/                       ← paquete privado: playa/xplaya-core
├── src/
│   ├── XplayaCoreBundle.php
│   ├── DependencyInjection/
│   │   ├── XplayaCoreExtension.php
│   │   ├── Configuration.php
│   │   └── CompilerPass/EntityDefinitionPass.php
│   ├── Domain/{Entity,Permission}/         ← tal cual está hoy
│   ├── Contract/                            ← tal cual está hoy
│   ├── Access/                              ← tal cual está hoy
│   ├── Security/                            ← nuevo: XplayaVoter, UserContextFactory
│   ├── Infrastructure/Persistence/
│   ├── Controller/
│   └── Resources/
│       ├── config/services.yaml
│       └── i18n/
└── composer.json

autofocus/                         ← la instancia de UN cliente: app Symfony delgada
├── composer.json                  → require: playa/xplaya-core
├── config/{bundles.php,packages/,routes/,services.yaml}
├── src/
│   ├── Kernel.php
│   └── Custom/                    ← el bundle custom de ESTE cliente
├── public/index.php
└── var/
```

En desarrollo los dos viven en un monorepo y se enlazan con un `path repository` (`{"type":"path","url":"../xplaya-core"}`), así editas ambos sin publicar nada. En producción, `playa/xplaya-core` sale de un Satis privado o de un repo VCS con tags. Actualizar el motor en una instancia es `composer update playa/xplaya-core`; nada dentro de `src/Custom/` se toca ni se puede tocar. Eso es lo que pedías, hecho estructura en vez de convención.

# 3. Los tres mecanismos de extensión, mapeados a tus seis requisitos

## 3.1 Servicios etiquetados + compiler pass → tu `EntityRegistry`, pero abierto

Hoy `EntityRegistry::all()` tiene un array escrito a mano. Bajo Symfony eso se convierte en un colector:

```php
// En el bundle custom del cliente. Core no se entera, no se recompila, no cambia.
#[AutoconfigureTag('xplaya.entity')]
final class ContractDefinition extends EntityDefinition { /* ... */ }
```

```yaml
# xplaya-core/src/Resources/config/services.yaml
Xplaya\CoreBundle\Domain\Entity\EntityRegistry:
    arguments: [!tagged_iterator xplaya.entity]
```

Agregar una entidad = dejar caer una clase con una etiqueta. Esto sirve simultáneamente a tres de tus requisitos: **extensión** (el cliente agrega sin tocar el núcleo), **atomización** (una entidad = una clase = un servicio) y **encapsulamiento** (el registro no sabe de dónde vinieron).

Y es exactamente la costura donde enchufa la Fase 2: un `DatabaseEntityDefinitionProvider` que lea metadata desde tablas y produzca definiciones es simplemente otro servicio etiquetado. El Entity Manager dinámico deja de ser una reescritura y pasa a ser un proveedor más.

## 3.2 Decoración de servicios → cambiar el comportamiento del núcleo sin editarlo

```yaml
Autofocus\Access\AuditedDataAccess:
    decorates: Xplaya\CoreBundle\Contract\DataAccessInterface
    arguments: ['@.inner']
```

El cliente envuelve `DataAccess` para agregar auditoría, o `FieldSecurity` para una regla propia de su vertical. El original llega como `@.inner`. El código de core queda literalmente sin modificar. Esto es estrictamente mejor que "heredo la clase y ojalá nadie rompa nada": el contrato es la interfaz, y quien decora está obligado a cumplirla.

## 3.3 Eventos → ganchos sin acoplamiento

`DataAccess` despacha `RecordCreatedEvent` / `BeforeUpdateEvent`. El futuro addon de contactabilidad se suscribe desde su propio bundle. Core no sabe que existe.

# 4. Seguridad: la mitad que Symfony sí resuelve, y la que no

Esta es la distinción que hace que todo el motor sobreviva la migración, y vale la pena tenerla explícita:

**"¿Puede este actor hacer X sobre ESTE objeto que ya tengo en la mano?"** — Symfony lo resuelve con Voters, y nosotros nos enchufamos ahí:

```php
final class XplayaVoter extends Voter
{
    public function __construct(
        private readonly ScopeResolverInterface $scopeResolver,
        private readonly UserContextFactory $userContexts,
    ) {}

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $actor = $this->userContexts->fromToken($token);

        return $this->scopeResolver->rolesWithAccessToRow(
            $actor, $subject->entityType, Action::from($attribute), $subject->row,
        ) !== [];
    }
}
```

El pago de esto es grande: `denyAccessUnlessGranted('edit', $account)`, el atributo `#[IsGranted]` en controladores y `is_granted()` en Twig empiezan a funcionar contra **nuestro** motor. Cualquier herramienta del ecosistema que hable la seguridad de Symfony hereda nuestros permisos sin adaptador. El motor deja de ser a medida y pasa a ser interoperable. Detalle que encaja solo: la estrategia por defecto de los voters es `affirmative` — gana el que concede — que es literalmente la semántica de unión de roles que ya implementamos.

**"¿QUÉ filas puede listar este actor?"** — esto no lo resuelve nadie, y es `ScopeResolver::resolve()`, que se queda tal cual. Un voter no puede hacerlo: vota sobre un objeto a la vez, así que usarlo para filtrar una lista significa traer todo primero y descartar después. Por eso el motor no es reinvención: la mitad cara sigue siendo nuestra.

# 5. La decisión de fondo: ORM o seguir con DBAL

Te debo una corrección de lo que dije antes. Rechazamos el ORM (en el contexto de Laravel) porque `$account->contacts` se salta el ACL. **Con Doctrine eso deja de ser cierto**: un `SQLFilter` inyecta tu predicado en toda consulta de esa entidad, incluidas las asociaciones perezosas. Es un argumento genuinamente fuerte a favor del ORM y sería deshonesto no ponerlo sobre la mesa.

Aun así recomiendo seguir con DBAL, por cuatro razones concretas:

1. **El filtro protege el camino del ORM, y la Fase 2 tiene que salirse de él.** Una entidad creada en runtime no tiene clase PHP; el Entity Manager dinámico va a consultar por fuera del ORM por definición. Terminarías con dos caminos y una garantía que vale en uno solo — que es peor que una garantía única y bien entendida.
2. **El ORM es clase-por-entidad; tu modelo es definición-como-dato.** Se puede puentear (un `MappingDriver` propio que construya `ClassMetadata` desde nuestros `EntityDefinition`) y hasta es elegante, pero es infraestructura que mantienes tú, con las aristas de Doctrine — identity map, semántica de `flush`, hidratación — encima.
3. **Hidratar objetos completos para enmascarar campos después es trabajo que tiras.** Con DBAL seleccionas exactamente las columnas legibles para ese actor sobre esa fila. Con el ORM traes la entidad entera y luego escondes la mitad.
4. Ya está escrito y verificado contra MariaDB real.

**Pero le agrego la garantía estructural que el filtro te daba, por otra vía:** `Doctrine\DBAL\Connection` se inyecta en **un único servicio de todo el sistema** — el adaptador de persistencia de `DataAccess` — declarado privado. Ningún otro servicio puede pedirla, no por disciplina sino porque el contenedor no se la entrega. Y eso se verifica en CI (ver §6). El resultado es el mismo cierre estructural, sin el ORM.

# 6. Tus directrices, pero que se cumplen solas

Pediste un manual para desarrolladores y archivos `.md` con instrucciones para IA. Ambos sí, y agrego la pieza que hace la diferencia entre una directriz y un documento que nadie lee:

**Para humanos:** `docs/manual-desarrollador.md` — cómo agregar una entidad, cómo extender sin tocar core, cómo se resuelve un permiso de punta a punta, qué NO hacer nunca.

**Para IA:** `CLAUDE.md` en la raíz — es la convención que Claude Code lee automáticamente al abrir el proyecto. Y `CLAUDE.md` por subdirectorio para reglas locales: uno en `src/Access/` que diga "nunca construyas SQL de permisos fuera de `ScopeResolver`; si necesitas un predicado nuevo, va acá", uno en `src/Schema/Definition/` que explique la regla camelCase/snake_case. Se leen solos, en el momento en que importan.

**Y lo que de verdad hace que se cumplan: verificarlas en el pipeline.**

- **Deptrac** (`deptrac/deptrac`) — declaras capas y reglas entre ellas. Las que finalmente quedaron están en `deptrac.yaml` y se explican en docs/11 §3: `Access` no depende de nada, `Schema` depende de `Access` y nunca al revés, y ninguna capa del núcleo depende de `Custom`. Una violación es un build rojo, no un comentario que alguien ignoró en un code review. Esto convierte tus seis requisitos —encapsulamiento, atomización, control de acceso a datos— en aserciones ejecutables.
- **PHPStan** nivel máximo con `phpstan/phpstan-symfony`.
- **PHP-CS-Fixer** con el ruleset de Symfony.
- **Rector** — te automatiza buena parte del salto entre versiones mayores de Symfony, que es tu costo recurrente con N instancias.

# 7. Atomización y encapsulamiento, en concreto

- **Servicios privados por defecto** desde Symfony 4: no existe `$container->get()`. O te inyectan, o no existes. Eso es encapsulamiento real, garantizado por el contenedor.
- **Controladores invocables** (`__invoke`): un caso de uso, una clase, una responsabilidad.
- **Symfony Messenger**: cada operación se vuelve un mensaje con su handler — atomización hoy, y el día que el addon de contactabilidad necesite correr asíncrono es cambiar una línea de transporte, no reescribir.

# 8. Lo que hay que decidir antes de ejecutar

1. **¿7.4 LTS u 8.1?** — recomiendo 7.4 LTS, por §1.
2. **¿ORM o DBAL?** — recomiendo DBAL con la `Connection` encerrada en un único servicio privado, por §5.
3. **¿Monorepo con `path repository` ahora, o `playa/xplaya-core` como paquete privado desde el día uno?** — recomiendo monorepo + path repository ahora (es reversible y no necesitas montar un Satis todavía), pero con la separación de carpetas y `composer.json` ya hecha, para que publicarlo después sea un trámite y no una refactorización.
4. **¿API Platform o controladores propios?** — recomiendo controladores propios en esta fase. API Platform es excelente pero asume Doctrine ORM y trae su propio modelo de serialización y de seguridad por campo, que duplicaría a `FieldSecurity`. Con `DataAccess` ya construido, un controlador REST es delgado.

# 9. Nota aparte: el proyecto todavía no está en git

No hay repositorio en la carpeta. Antes de reestructurar hacia bundles conviene inicializarlo — no por ceremonia, sino porque el plan de core-como-paquete depende de tags de versión, y porque una reestructuración sin punto de retorno es innecesariamente incómoda.
