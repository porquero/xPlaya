# 79 — Setup IA, ronda 4 (B052): generador de plan con IA

Cuarta ronda de `docs/setup-ia-plan-de-implementacion.md`. El paso 1 de la
pantalla ya genera el plan: la persona escribe qué necesita, la IA propone un
plan y este aparece en el editor del paso 2, donde se valida y se acepta como
cualquier plan pegado a mano. Nada cambia en validar, editar o ejecutar.

## Qué quedó

| Pieza | Capa | Para qué sirve |
|---|---|---|
| `AiCompletionInterface` | `Access/Contract` | La única costura con un proveedor de IA: `complete(system, mensajes): string`. |
| `AiUnavailableException` | `Access/Exception` | Falta la clave, el proveedor falló o la respuesta vino cortada. El mensaje se muestra tal cual. |
| `AnthropicCompletion` | `Infrastructure/Ai` | Messages API de Anthropic con el cliente HTTP de Symfony. Una llamada, sin streaming. |
| `OpenRouterCompletion` | `Infrastructure/Ai` | OpenRouter (API compatible con OpenAI). Misma interfaz y mismos errores que Anthropic. |
| `ConfiguredAiCompletion` | `Infrastructure/Ai` | Elige el proveedor según `AI_PROVIDER` (`claude` por defecto, `openrouter`). |
| `PlanGeneratorInterface`, `AiPlanGenerator`, `PlanGenerationResult` | `Admin/SetupIa` | Arma el prompt, llama a la IA, lee y valida la respuesta y hace **un** reintento con los errores. |
| `SetupPlanPrompt` | `Admin/SetupIa` | Texto de sistema (contexto + formato), mensaje con la foto del esquema y mensaje de reintento. |
| `SchemaSnapshotSource` | `Admin/SetupIa` | De dónde sale la foto; `SchemaSnapshotBuilder` la implementa. Permite probar el generador sin base. |
| `SetupIaGenerateController` | `Http/Controller` | `POST /admin/setup-ia/generate` (`ROLE_ADMIN`, con CSRF como los demás). |
| `PhysicalTableCatalogInterface` (la implementa `SchemaGateway::physicalTableNames()`) | `Access/Contract`, `Infrastructure/Persistence` | Lista las tablas reales de la base (`SHOW TABLES`). Va en `SchemaGateway` porque `ConnectionIsolationPass` solo deja recibir la conexión a los servicios de su lista; así no se agrega ninguno. |

Textos que lee la IA (`packages/xplaya-core/src/Resources/setup_ia/`):
`prompt-contexto.md` (el bloque de contexto de xPlaya, copia del documento de
contexto) y `prompt-formato.md` (formato de salida y reglas de validación). La
lista de operaciones y los límites del prompt se generan desde
`OperationCatalog` y `SetupPlanValidator`, así que no se pueden desfasar de
lo que el parser acepta. **Estos dos archivos son ahora la versión viva del
prompt**; para cambiar cómo se comporta la IA se editan ahí.

Desvío respecto del plan: la interfaz que aísla al proveedor es
`AiCompletionInterface` (texto entra, texto sale) y `PlanGeneratorInterface`
vive en `Admin/SetupIa`. Con `PlanGeneratorInterface` en `Access/Contract`, la
capa `Infrastructure` (que solo puede ver `Access`) habría necesitado importar
clases de `Admin`, y deptrac lo prohíbe. Cambiar de proveedor sigue siendo
cambiar un alias en `services.yaml`.

## Cómo se comporta

1. La instrucción (máx. 4000 caracteres) se envía junto con el texto de
   sistema y la foto del esquema actual (que ahora incluye `reservedTables`).
2. La respuesta se limpia de cercas de código y texto alrededor (se toma del
   primer `{` al último `}`), se lee con `SetupPlanParser` y se valida con
   `SetupPlanValidator`, las mismas reglas que "Validar".
3. Si no pasa, **un reintento**: se le devuelve a la IA su respuesta y la
   lista de errores (`[op3 · V8] …`) y se le pide el plan completo.
4. Si sigue mal, se entrega igual el último intento con sus problemas, para
   corregirlo a mano en el paso 2. Si falla la llamada del reintento, se
   entrega el primer intento.
5. Si la IA no está configurada o el proveedor falla, la pantalla muestra el
   mensaje y el resto (pegar, validar, ejecutar) sigue funcionando.

El plan nunca se ejecuta solo: queda en el editor y la persona debe pulsar
"Aceptar y ejecutar". La sesión se libera antes de llamar a la IA para no
bloquear otras pestañas, y el controlador sube el límite de tiempo de PHP a
600 s (una generación larga puede tardar más de 30 s, y el reintento hace una segunda llamada).

## Configuración (en el servidor, nunca en pantalla ni en la base)

En `backend/.env.local` (no se commitea). `AI_PROVIDER` elige el proveedor;
si no se define, se usa `claude`:

```
AI_PROVIDER=claude                    # claude (por defecto) | openrouter

# AI_PROVIDER=claude  (API de Anthropic)
ANTHROPIC_API_KEY=sk-ant-...
SETUP_IA_MODEL=claude-sonnet-5-5      # opcional; ese es el valor por defecto
SETUP_IA_EFFORT=medium                # opcional: low | medium (defecto) | high | xhigh | max | off

# AI_PROVIDER=openrouter  (openrouter.ai)
OPENROUTER_API_KEY=sk-or-...
OPENROUTER_MODEL=anthropic/claude-sonnet-4.6   # opcional; formato proveedor/modelo
```

`SETUP_IA_EFFORT` controla cuánto razona Claude antes de responder. Los modelos
recientes (Sonnet 5.5 en adelante) razonan por defecto con esfuerzo `high`, y esos
tokens cuentan contra el límite de salida: con un requerimiento grande podían
agotar los tokens antes de terminar de escribir el plan y la respuesta llegaba
cortada. Con `medium` el razonamiento es menor y el plan cabe. Si cambias a un
modelo que no acepta el parámetro, usa `off` y no se envía. La llamada a Claude pide hasta
24.000 tokens de salida. Ambos proveedores esperan hasta 270 s; si se agota, el
mensaje dice que el proveedor tardó más de lo permitido (los modelos gratuitos de
OpenRouter suelen ser lentos) y ya no habla de falla de conexión.

Cada proveedor tiene su propia clave y su propio modelo, porque los IDs no son
intercambiables (en Anthropic `claude-sonnet-5-5`; en OpenRouter
`anthropic/...`, `openai/...`, etc.). Después de cambiar `.env.local` hay que
limpiar la caché (`php bin/console cache:clear`).

Sin la clave del proveedor elegido, el botón responde "La IA no está
configurada: falta la variable de entorno …" con el nombre exacto de la
variable. Un `AI_PROVIDER` desconocido responde con un mensaje que lista los
valores válidos. En ambos casos el resto de la pantalla sigue funcionando con
planes pegados a mano. Los IDs de modelo de Anthropic no tienen alias: hay que
escribir el ID exacto.

### Cómo se elige el proveedor

`ConfiguredAiCompletion` es el servicio que el sistema recibe como
`AiCompletionInterface`: lee `AI_PROVIDER` y delega en `AnthropicCompletion` o
en `OpenRouterCompletion`. El generador, el validador y la pantalla no saben
cuál está activo. OpenRouter usa su API compatible con OpenAI
(`POST https://openrouter.ai/api/v1/chat/completions`, el prompt de sistema
viaja como primer mensaje) y se tratan igual los errores con estado 4xx/5xx, un
error dentro de una respuesta 200, el corte por largo (`finish_reason: length`)
y la respuesta vacía. Sumar un proveedor nuevo es crear su clase y agregar una
entrada en `ConfiguredAiCompletion`.

### Qué muestra la pantalla

Bajo el botón "Generar plan con IA" aparece una línea con el proveedor y el modelo
activos, por ejemplo `IA: Claude · claude-sonnet-5-5 · esfuerzo medium` o
`IA: OpenRouter · anthropic/claude-sonnet-4.6`. Al terminar, la alerta verde repite
"Plan generado con …". Si falta la clave del proveedor elegido, la línea lo avisa
("· falta OPENROUTER_API_KEY"), y un `AI_PROVIDER` inválido aparece como el mensaje
de error correspondiente. Nunca se muestra la clave. Cada proveedor implementa
`AiProviderInfoInterface` (`describe()`), y `ConfiguredAiCompletion` delega en el
que esté activo.

## Cierre del hueco de tablas del sistema

El validador solo conocía entidades y relaciones, así que un plan con
`"table": "label"` pasaba y fallaba al ejecutar (la tabla `xplaya_label` ya
existe). Ahora `SchemaSnapshotBuilder` lee las tablas reales con
`PhysicalTableCatalogInterface`, las deja en la foto como `reservedTables`
(sin prefijo) y `SimulatedSchema` las cuenta como usadas: `createEntity.table`
y `createManyToManyRelation.viaTable` chocan con V7 antes de ejecutar. Por eso
el ejemplo `ejemplo-con-fallo.json` pasó a `ejemplo-tabla-del-sistema.json`
("Plan que choca con una tabla del sistema (V7)"): ya no falla al ejecutar,
se rechaza al validar. La reanudación tras un fallo real sigue cubierta por
`SetupPlanExecutorTest`.

## Módulo del menú

Lo que crea un plan queda ordenado como submenú de un módulo. El plan trae una
clave opcional `"modulo": {"nombre": "Checklist EPP", "icono": "folder"}` que la
IA propone y la persona puede editar en el paso 2 antes de ejecutar (sin `icono`,
se usa `folder`; el nombre admite hasta 60 caracteres). Cada entidad nueva se
mueve al módulo con la operación `addEntityToModule` (`{"entity": "Producto"}`),
que la IA agrega después de crear las entidades; si la persona quiere una
entidad suelta en el menú, borra esa operación.

- **Validación (V16):** la operación exige que el plan declare `modulo`, que la
  entidad ya exista en ese punto y que no se repita.
- **Ejecución:** `MenuAdministrator::placeEntityInGroup()` busca el grupo por
  nombre (sin distinguir mayúsculas) y lo crea visible para todos los roles si
  no existe; luego mueve ahí el ítem de la entidad. Repetirla no duplica nada,
  así que reintentar tras un fallo es seguro. Si el nombre coincide con un grupo
  solo para administradores (por ejemplo "Administración"), falla con un
  mensaje pidiendo otro nombre.
- **Reanudar:** una vez que alguna entidad ya quedó en el módulo, `modulo` no se
  puede cambiar (igual que una operación hecha); antes de eso sí.
- La IA recibe la regla en `prompt-formato.md`: declara `modulo` siempre que el
  plan cree al menos una entidad nueva (una sola también). Si solo modifica
  entidades existentes, no lo declara. (La primera versión de la regla pedía dos
  o más entidades y un requerimiento de una sola, "notas personales", salió sin
  módulo.)
- El ejemplo de carnicería ahora trae `modulo` y dos `addEntityToModule` (14
  operaciones).

## Cómo se prueba

- Unitarios (`vendor\bin\phpunit --testsuite unit`): `AiPlanGeneratorTest`
  (11 casos: primer intento válido, cercas de código, reintento con errores,
  reintento fallido, respuesta que no es JSON, falla del reintento, falla de
  la primera llamada, instrucción vacía o larga, contenido del mensaje y del
  prompt), `AnthropicCompletionTest` (6 casos con `MockHttpClient`: sin clave,
  respuesta correcta, modelo propio, error 401, respuesta cortada, vacía) y
  dos casos nuevos de tablas del sistema y cuatro del módulo (V16) en `SetupPlanValidatorTest`, más
  pruebas del módulo en `SetupPlanParserTest` y `PlanRunTest`, y una de integración en
  `SetupPlanExecutorTest` (el grupo queda creado una sola vez y con las dos entidades dentro).
- Selección de proveedor (`AI_PROVIDER`): `OpenRouterCompletionTest` (8 casos con
  `MockHttpClient`: sin clave, respuesta correcta, prompt de sistema como primer
  mensaje, modelo propio, error 401, error dentro de un 200, respuesta cortada y
  vacía) y `ConfiguredAiCompletionTest` (4 casos: por defecto Claude, alias
  `anthropic`, `openrouter` sin importar mayúsculas, valor desconocido).
- `backend\vendor\bin\deptrac analyse --config-file=deptrac.yaml` (desde la raíz).
- **Con tu clave real** (yo no puedo llamar al proveedor desde aquí):
  1. Pon `ANTHROPIC_API_KEY` en `backend/.env.local` y limpia la caché.
  2. Administración → Setup IA → escribe "inventario para una carnicería con
     productos, categorías y proveedores" → "Generar plan con IA".
  3. El plan aparece en el paso 2 ya validado (verde) o con sus problemas.
     Anota cuántas veces pasa a la primera y cuántas necesita el reintento:
     es el insumo de la ronda 5.
  4. Prueba también: sin clave (mensaje claro), instrucción vacía, y una
     instrucción fuera de alcance ("mándame un correo cada lunes") que debe
     terminar en `noSoportado`.
