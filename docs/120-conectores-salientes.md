# 120 — Diseño: conectores con sistemas externos (Fase 1)

> **Estado: borrador para aprobar. No hay nada implementado.** Commit base del código descrito: `5aa09c0` más el trabajo sin commitear de la ronda de Setup IA y `file`.
> Los ejemplos usan un sistema externo genérico (un sistema de tickets); no corresponden a ningún cliente.
> Lo marcado _(decisión mía)_ lo elegí yo y está pendiente de confirmación. Lo marcado _(verificado)_ lo leí en el código.

## 1. Para qué

Muchos proyectos exigen que xPlaya **hable con sistemas ajenos** (un sistema de tickets, un ERP, un sistema de agendamiento): avisarles un cambio de estado, escribir una respuesta, traer registros o disponibilidad. Hoy no puede:

- Ninguna acción de regla hace una llamada HTTP (`ActionType` es un catálogo cerrado de ocho acciones, todas sobre registros propios).
- No hay dónde guardar la dirección y las credenciales de otro sistema, salvo la clave de la IA.
- La API genérica (`/api/entities/...`) sirve para que **otros nos empujen** datos, pero nosotros no empujamos ni consultamos a nadie.

Esta fase agrega una pieza **genérica**, configurable por un administrador, no un desarrollo a medida por cliente. Lo que cambia entre clientes es la configuración (qué sistema, qué operaciones, cuándo se llaman), no el código.

## 2. Qué ya existe y condiciona el diseño _(verificado)_

| Hallazgo | Consecuencia |
|---|---|
| Las reglas `eventual` corren **dentro de la misma petición**, justo después de guardar (`DataAccess::runEventualRules`). No hay cola. | Una llamada externa hecha ahí haría esperar a la persona (y podría colgar su guardado). Hay que sacar el envío de la petición. |
| El motor ya registra cada ejecución (`xplaya_automation_run`) con paso a paso, error y **reintento manual** que retoma desde el paso que falló. | No se reinventa el registro de fallos de las reglas; se reutiliza para la acción que encola. |
| El cron de cada minuto ya existe (`xplaya:automation:run-scheduled`) y la pantalla de administración avisa si se detuvo. | El despachador de llamadas se cuelga del mismo cron. No se exige un worker de Messenger. |
| `xplaya.pdo` se construye desde la conexión de Doctrine (`PdoFactory::fromDbal`): **es la misma conexión** que usa el guardado. | Una fila escrita en la cola dentro de una regla `atomic` entra en la **misma transacción** del guardado: si el guardado se deshace, la llamada nunca se encola (*outbox transaccional*). |
| Existe `OpenSslSecretCipher` (AES-256-GCM con `APP_SECRET`) y la IA ya guarda su clave cifrada. | Los secretos de los conectores usan el mismo cifrado. |
| La IA usa `HttpClientInterface` de Symfony. | Ya hay cliente HTTP en el proyecto; hay que declararlo en `composer.json` del paquete. |
| `GlobalPermission` ya delega áreas de administración (`printTemplateManage`, `automationManage`, `menuManage`) con voter. | Se suma `connectorManage` con el mismo patrón. |
| Regla 13: solo `Security/`, `Http/`, `Infrastructure/` y `Command/` importan Symfony. | La interfaz de "hacer una llamada" vive en `Access/Contract`; su implementación con Symfony, en `Infrastructure/Http`. |

## 3. Decisiones

_Confirmadas por Cristian, con dos precisiones: la mejora es genérica (no para un caso en particular) y debe soportar redes públicas y privadas según el caso; y OAuth queda fuera por ahora._

1. **Un conector define sus operaciones; la regla solo las nombra.** _(decisión mía)_ El administrador (con la persona de integración, a mano) declara una vez el sistema, sus credenciales y sus operaciones con nombre (`actualizarEstadoTicket`: `POST /tickets/{id}/estado`, cuerpo con tales campos). La regla dice *cuándo* llamarla y con *qué datos*. Así la IA de Setup IA nunca inventa una dirección ni un método, y los secretos nunca pasan por un plan.
2. **El envío es siempre asíncrono por una cola (*outbox*).** _(decisión mía)_ La regla solo encola; un despachador envía, reintenta y registra. Nunca se hace una llamada de red dentro de la petición de una persona.
3. **Despachador por el cron existente, más un empujón al terminar la petición.** _(decisión mía)_ El cron garantiza el envío y los reintentos. Además, al terminar la respuesta HTTP (`kernel.terminate`) se intenta enviar de inmediato lo recién encolado, de modo que lo normal salga en segundos y no en hasta un minuto. Si ese empujón falla, nada se pierde: el cron lo toma.
4. **Red pública o privada, según el conector.** _(confirmada)_ Cada conector se declara `public` o `private`. Uno público solo habla con direcciones públicas por `https`. Uno privado también puede llamar a la red interna (`http` o `https`), pero nunca al rango de enlace local `169.254.0.0/16` / `fe80::/10`, donde los proveedores de nube guardan sus credenciales de metadatos. **Solo un administrador de la plataforma** puede declarar un conector privado o cambiar su dirección; quien tiene el permiso delegado `connectorManage` puede editar el resto. Es la defensa contra SSRF: la decisión de alcanzar la red interna es explícita, por conector y de una persona con autoridad.
5. **La lectura es por réplica local, no consulta en vivo.** _(decisión mía)_ "Consultar disponibilidad en el sistema externo" se resuelve trayéndola cada N minutos a una entidad local (p. ej. `Disponibilidad`), con la que ya funcionan listados, `lookup()` y permisos. Una consulta en vivo desde un botón queda fuera de esta fase.
6. **Alcance de autenticación:** _(confirmada)_ ninguna, `Bearer`, cabecera con clave (`X-API-Key`) y `Basic`. Fuera por ahora: OAuth (con inicio de sesión de una persona o *client credentials*), certificados de cliente (mTLS) y SOAP. Si un sistema externo pide algo de lo excluido, se trata como ampliación de alcance.

## 4. Modelo de datos

Todo con `TableNaming::physical()` (regla 12), sin claves foráneas (regla 8), `deleted` en lugar de `DELETE` (regla 9). El SQL exacto irá en `database/migraciones/120-conectores-salientes.sql` (regla 15).

### 4.1 `xplaya_connector` — el sistema externo

| Columna | Qué guarda |
|---|---|
| `id`, `name` | `name` único, camelCase (`sistemaTickets`): lo que nombran las reglas |
| `label` | Texto visible (también por `xplaya_label`, regla 16) |
| `base_url` | `https://` (o `http://` si el conector es privado), sin usuario, parámetros ni `#`. Fija el único anfitrión al que puede ir cualquier llamada de este conector |
| `network` | `public` o `private` (decisión 4); solo la fija un administrador de la plataforma |
| `auth_type` | `none`, `bearer`, `apiKey`, `basic` |
| `auth_header_name`, `auth_username` | Nombre de la cabecera de la clave y usuario de `Basic`: no son secretos |
| `auth_secret` | Token, valor de la clave o contraseña, **cifrado** (`SecretCipherInterface`). Solo se puede **escribir**: la pantalla nunca lo vuelve a mostrar y dejarlo en blanco al editar conserva el guardado |
| `static_headers` | Cabeceras no secretas (p. ej. `Accept`) |
| `timeout_seconds` | Total por llamada, 15 por defecto, máximo 60 |
| `max_attempts` | 6 por defecto |
| `is_active` | Apagado = las llamadas quedan en cola sin enviarse |

### 4.2 `xplaya_connector_operation` — lo que se puede hacer con él

| Columna | Qué guarda |
|---|---|
| `connector_id`, `code` | `code` único dentro del conector (`actualizarEstadoTicket`) |
| `kind` | `call` (empuja, ver §5) o `pull` (trae, ver §6) |
| `method`, `path_template` | `POST`, `/tickets/{id}/estado`. Los `{marcadores}` son parámetros, se escapan al insertarlos |
| `query_template` | Parámetros de URL, lista de `{name, param}` o literal |
| `body_template` | Estructura JSON: lista de `{path, param}` o `{path, literal}`, con `path` en notación de puntos (`ticket.estado`), así se arman cuerpos anidados |
| `params` | Los parámetros que acepta, con tipo (`string`, `number`, `boolean`) y si son obligatorios. Es lo que valida la regla y lo que ve Setup IA |
| `success_codes` | Por defecto cualquier 2xx |
| `pull_config` | Solo `kind = pull`, ver §6 |

Una operación nunca puede cambiar el anfitrión: `base_url` + `path_template`, nada más. No se aceptan redirecciones (`max_redirects = 0`).

### 4.3 `xplaya_outbound_call` — la cola y el historial

| Columna | Qué guarda |
|---|---|
| `id`, `connector_id`, `operation_code` | Qué se llamó |
| `rule_id`, `entity_name`, `record_id` | Quién y sobre qué registro lo originó |
| `idempotency_key` | **Único**. `regla\|registro\|disparo\|paso`, igual criterio que `uq_automation_run_trigger`. Encolar dos veces lo mismo es un no-op, y se envía al sistema externo como cabecera `Idempotency-Key` para que él también pueda deduplicar |
| `request_body`, `request_path` | Lo ya armado, para reintentar sin recalcular |
| `on_success` | Qué campos del registro de origen llenar con la respuesta (§5.3) |
| `status` | `pending`, `sending`, `done`, `failed` (se reintentará), `dead` (agotó intentos o error permanente) |
| `attempts`, `next_attempt_at`, `locked_until` | Reintentos y reclamo |
| `http_status`, `response_excerpt`, `error_message` | Resultado, truncado |
| `created_at`, `finished_at`, `deleted` | |

Índices por `(status, next_attempt_at)` y por `(entity_name, record_id)`.

**Datos personales.** El cuerpo de una llamada puede llevar datos de personas. Se guarda solo lo necesario para reintentar, se **enmascaran en el registro visible** los campos marcados `personalData`, y un trabajo de retención (parámetro de la instancia, 90 días por defecto) **vacía** `request_body` y `response_excerpt` de lo ya terminado (con `UPDATE`, nunca `DELETE`). Las cabeceras de autenticación jamás se guardan.

### 4.4 Extensión del permiso

`GlobalPermission::ConnectorManage` (`connectorManage`), delegable como `automationManage`, con voter `xplaya.connectorManage`. El administrador de plataforma entra siempre. El seed no se lo da a ningún rol.

## 5. Empujar: la acción `callConnector`

### 5.1 Forma en una regla

```json
{
  "type": "callConnector",
  "connector": "sistemaTickets",
  "operation": "actualizarEstadoTicket",
  "params": [
    {"field": "id",     "formula": "codigoExterno"},
    {"field": "estado", "formula": "estado"},
    {"field": "nota",   "value": "Resuelto por soporte"}
  ],
  "onSuccess": [
    {"field": "sincronizadoAt", "formula": "now()"}
  ]
}
```

Reutiliza lo que ya hay: cada `params[]` es una asignación igual a las de `createRecord` (`value` **o** `formula`, evaluada sobre el registro de la regla con el mismo `ExpressionEvaluatorInterface`). El tipo del resultado se respeta al armar el JSON (un número sigue siendo número).

Una acción nueva en el catálogo cerrado (`ActionType::CallConnector`) con su análisis en `AutomationRuleParser` y su comprobación en `AutomationRuleValidator`:

- el conector y la operación existen y están activos;
- los `params` cubren exactamente los obligatorios de la operación, sin nombres desconocidos, y cada fórmula compila contra la entidad;
- cada campo de `onSuccess` existe y no es el de otra entidad.

Se puede combinar con las demás acciones y con condiciones (`changed`, `equals`…), de modo que "avisar al sistema de tickets solo cuando el estado pasa a Resuelto" es una regla de tres líneas.

### 5.2 Qué hace `ActionRunner`

1. Evalúa los `params` sobre el registro (hasta aquí, igual que `createRecord`).
2. Arma ruta y cuerpo según la operación y **inserta una fila `pending`** en `xplaya_outbound_call` por la misma conexión del guardado.
3. Termina. **No hay red en este paso.**

Con `executionMode: atomic` (el recomendado para esto) la fila entra o no con el guardado: si el guardado se deshace, no queda llamada huérfana; si se confirma, la llamada queda garantizada. Con `eventual` la fila se escribe en la transacción propia del paso, y el registro de ejecución existente cubre el fallo de encolar.

### 5.3 Despachador

Un servicio `OutboundDispatcher` (en `Access/Connector`, sin Symfony) y un comando `xplaya:connector:dispatch` enganchado al cron de cada minuto:

1. **Reclama** un lote (20) con `UPDATE ... SET status='sending', locked_until=now+90s WHERE status IN ('pending','failed') AND next_attempt_at <= now` y confirma cuáles filas ganó. Si el proceso muere, `locked_until` vence y otra pasada la retoma. Sin dependencia de Symfony Lock para esto.
2. **Respeta el orden por registro y conector:** no envía una llamada si hay otra más antigua del mismo `(conector, registro)` aún sin terminar. Importa para estados sucesivos (asignado → resuelto), que no deben llegar al revés.
3. Hace la llamada mediante `HttpCallerInterface` (§7).
4. **Clasifica:**
   - éxito (código en `success_codes`) → `done`; aplica `onSuccess` con `DataAccess::update` como actor Sistema (pasa por permisos, fórmulas y reglas como cualquier cambio);
   - `408`, `429`, `5xx`, tiempo agotado, error de red → `failed` con reintento y espera creciente: 1, 5, 15 min, 1, 6 y 24 h (respetando `Retry-After`);
   - otro `4xx` (petición mal armada, credencial rechazada `401/403`) → `dead` de inmediato: reintentar no lo arregla.
5. Al agotar intentos → `dead`, y se agrega un comentario al historial del registro de origen ("No se pudo avisar al sistema de tickets tras 6 intentos: …"), usando el mecanismo de `addComment` de reglas.
6. Un `401` en `oauthClientCredentials` renueva el token **una vez** y reintenta en el acto antes de contarlo como fallo.

Presupuesto de tiempo por pasada: 50 s, para que dos pasadas del cron no se pisen (el comando toma un `Lock` para no solaparse).

### 5.4 Pantalla `/admin/connectors/calls`

Lista de la cola y el historial con filtros por conector, estado y registro, detalle de cada intento (código, extracto, error), y acciones **Reintentar** (vuelve a `pending`) y **Descartar** (pasa a `dead` con motivo). Un contador de `dead` y `failed` aparece en el aviso del panel de administración, igual que el aviso de cron detenido.

## 6. Traer: operaciones `pull`

Una operación `pull` es una lectura programada que **crea o actualiza registros locales**. Su `pull_config`:

```json
{
  "schedule": "*/5 * * * *",
  "itemsPath": "data.tickets",
  "entity": "Ticket",
  "externalIdField": "codigoExterno",
  "externalIdPath": "id",
  "mapping": [
    {"field": "name",      "path": "titulo"},
    {"field": "prioridad", "path": "prioridad.codigo", "valueMap": {"1": "alta", "2": "media"}},
    {"field": "telefono",  "path": "contacto.telefono"}
  ],
  "sinceParam": "desde",
  "pageParam": "pagina",
  "maxPages": 20
}
```

Comportamiento:

- Corre desde el mismo cron (un `PullRunner` junto a `ScheduledRuleRunner`), con `schedule` de cinco campos y el `CronScheduleCalculator` que ya existe.
- Cada elemento se **inserta o actualiza** (upsert) buscando por `externalIdField` con un filtro de igualdad de `DataAccess::list`; nunca SQL propio (regla 1). Todo el trabajo se hace como actor Sistema por `DataAccess`, así que las fórmulas y las reglas del registro se disparan igual que en un alta manual (un ticket traído dispara la regla de asignación).
- `valueMap` traduce códigos del sistema externo a los valores de una Lista; un valor sin traducción **no escribe** y se cuenta como advertencia, no como error silencioso.
- `sinceParam` guarda el cursor del último éxito, para pedir solo lo nuevo.
- Topes: `maxPages` y 5.000 elementos por pasada; pasarse se informa, no se recorta en silencio (mismo criterio que `ScheduledRuleRunner`).
- Resultado de cada corrida (leídos, creados, actualizados, omitidos, errores) visible en `/admin/connectors/pulls`.

Como en el envío, un fallo de red no pierde nada: se reintenta en la próxima pasada. Un elemento inválido (falla la validación de un campo) se registra y se sigue con el resto.

**Archivos:** traer datos desde un archivo CSV no es parte de esta fase; vive en la Fase 2 (importación de CSV), que reutiliza la misma entidad con `externalIdField` y el mismo mapeo.

## 7. Seguridad

| Riesgo | Defensa |
|---|---|
| **SSRF**: usar xPlaya para llamar a la red interna | `base_url` fija el anfitrión; solo `https`; el cliente HTTP se envuelve en `NoPrivateNetworkHttpClient` de Symfony (resuelve el DNS y rechaza redes privadas, de loopback y de enlace local, también las que se disfrazan de IPv6 o decimal); sin redirecciones; salvo `XPLAYA_CONNECTOR_ALLOW_PRIVATE` |
| Fuga de secretos | Cifrados con `SecretCipherInterface`; solo escritura en pantalla; nunca en `request_body`, registros, historial ni mensajes de error; un secreto vacío en edición significa "no cambiar" |
| Quién configura | Solo `ROLE_ADMIN` o `connectorManage`. Un plan de Setup IA **no crea ni modifica conectores** (los secretos no pasan por un plan) |
| Una regla que llama a donde no debe | La regla solo nombra una operación ya declarada; no hay URL, método ni cabecera libres en ella |
| Respuesta enorme o lenta | Tope de 1 MB leído, tiempo total acotado, no se interpreta como HTML |
| Datos personales hacia terceros | Solo viajan los campos que la operación declara; enmascarado en el registro visible; retención acotada; el administrador ve exactamente qué se envía en la plantilla de la operación |
| Bucle: la respuesta (`onSuccess`) dispara otra regla que vuelve a llamar | La llave de idempotencia lo corta por `(regla, registro, disparo)`; documentar que `onSuccess` debe escribir campos que la regla no vigila |
| Tormenta de reintentos | Espera creciente, máximo por conector, `dead` en errores permanentes, un solo lote por pasada |

Y regla 14: ningún mensaje de error ni texto de pantalla cita `docs/NN`.

## 8. Piezas por capa (reglas 1, 7, 10, 13)

| Capa | Archivos nuevos o tocados |
|---|---|
| `Access/Contract` | `ConnectorGatewayInterface`, `OutboundCallGatewayInterface`, `HttpCallerInterface` (recibe una petición ya armada, devuelve código/extracto/`Retry-After`), `ConnectorSecretsInterface` si hace falta separar |
| `Access/Connector` | `Connector`, `ConnectorOperation`, `OutboundCall`, `OperationRenderer` (ruta, consulta y cuerpo a partir de parámetros), `OutboundDispatcher`, `PullRunner`, `BackoffPolicy` |
| `Access/Automation` | `ActionType::CallConnector`, campos nuevos de `RuleAction`, `AutomationRuleParser`, `AutomationRuleValidator`, `ActionRunner::callConnector()` |
| `Access/Permission` | `GlobalPermission::ConnectorManage` |
| `Admin` | `ConnectorAdministrator` (alta, edición, prueba, validación de operaciones; sin Symfony) |
| `Infrastructure/Persistence` | `PdoConnectorGateway`, `PdoOutboundCallGateway` (a `ConnectionIsolationPass::ALLOWED`) |
| `Infrastructure/Http` | `SymfonyHttpCaller` (con `NoPrivateNetworkHttpClient`, OAuth, tope de lectura) |
| `Command` | `DispatchConnectorCallsCommand`, `PurgeConnectorLogsCommand`; el cron existente pasa a invocar al despachador y al `PullRunner` |
| `Http` | `Connector*Controller` (lista, alta, edición, **Probar conexión**, cola, reintentar, descartar), `kernel.terminate` para el empujón |
| `Resources` | Vistas `admin/connectors/*.html.twig`, entrada de menú, etiquetas es_ES y en_US en `xplaya_label` (regla 16) |
| `database` | `schema.sql` (forma final) y `migraciones/120-conectores-salientes.sql` |
| `Admin/SetupIa` | `callConnector` en el catálogo y el validador (§9) |

`deptrac.yaml` no necesita cambios: todo respeta las dependencias existentes.

## 9. Setup IA

- `OperationCatalog`/`SetupPlanValidator`: la acción `callConnector` dentro de `addAutomationRule`, validada contra los **conectores y operaciones ya existentes** (el `SchemaSnapshot` pasa a incluir sus nombres, sus parámetros y su tipo).
- `prompt-contexto.md`: sección nueva con las operaciones disponibles de la instancia, dichas como "conectores declarados: nombre, operaciones y parámetros", y la regla de que la IA **nunca** define conectores ni secretos: si el requerimiento pide integrar un sistema que no está declarado, lo anota en "No soportado" y en `supuestos` ("declarar el conector X con la operación Y").
- Se retira de la sección "No existe" lo que esta fase cubra (llamadas a sistemas externos) y se deja lo que no (consulta en vivo, OAuth de persona, SOAP).

## 10. Pruebas

- **Unidad (PHP puro):** `OperationRenderer` (escape de marcadores, tipos en el cuerpo, rutas anidadas), `BackoffPolicy`, clasificación de códigos, parser y validador de la acción, `PullRunner` con mapeo, `valueMap` y cursor, orden por registro. `HttpCallerInterface` con un doble.
- **Seguridad:** una batería de direcciones (`127.0.0.1`, `10.x`, `169.254.169.254`, `[::1]`, `0x7f000001`, nombres que resuelven a privadas) contra el cliente envuelto; redirección rechazada; secreto ausente de registros y de mensajes de error.
- **Integración (MariaDB):** encolado dentro de una regla `atomic` que luego falla ⇒ no queda fila; reclamo concurrente de dos despachadores ⇒ cada fila se envía una vez; idempotencia ante doble disparo; `onSuccess` escribe y dispara reglas; `dead` agrega el comentario al historial.
- **Banco de Setup IA:** un caso de integración con un sistema de tickets, con un conector simulado.

## 11. Entrega en tramos

| Tramo | Contenido | Desbloquea |
|---|---|---|
| **1a** | Tablas, `ConnectorAdministrator`, pantalla de conectores y operaciones, secretos cifrados, **Probar conexión**, `SymfonyHttpCaller` con la defensa SSRF, permiso `connectorManage` | Poder declarar un sistema externo y verificar que responde |
| **1b** | Acción `callConnector`, cola, despachador, comando y cron, orden por registro, reintentos, `onSuccess`, comentario en `dead` | **Escribir** de vuelta estados y respuestas en el sistema externo |
| **1c** | Pantalla de cola e historial, reintentar y descartar, aviso en el panel, retención de datos | Operarlo y auditarlo |
| **1d** | Operaciones `pull` y `PullRunner`, pantalla de corridas | **Leer** registros y disponibilidad del sistema externo |
| **1e** | Empujón en `kernel.terminate`; Setup IA (`callConnector` y prompt) | Latencia de segundos; que la IA arme los planes |
| **1f** | Alta/actualización por llave externa en la API genérica (`PUT` por `externalId`), para que ellos también puedan empujarnos sin duplicar | Entrada por API sin duplicados |

Cada tramo deja el sistema funcionando y es útil por sí solo; **1a + 1b** ya cubren "escribir en un sistema externo", y **1d** la lectura.

## 12. Decisiones de producto por tomar

1. **Visibilidad del detalle de una llamada** (puede incluir datos personales): propongo solo `connectorManage` y el administrador de plataforma.
2. **Retención de los cuerpos de llamada:** 90 días por defecto, configurable por instancia. Reduce la exposición de datos, pero no reemplaza una política de eliminación propia de quien opere la instancia.
3. **Redes privadas:** por conector, solo las declara un administrador de la plataforma (decisión 4). _Resuelto._

## 13. Estado del tramo 1a

Implementado: tablas `xplaya_connector`/`xplaya_connector_operation` (`database/migraciones/120-conectores-salientes.sql`), `ConnectorAdministrator` (validación completa de direcciones, operaciones y marcadores `{parametro}`), `OperationRenderer`, `SymfonyHttpCaller` con defensa SSRF por red, pantallas `/admin/connectors` (conector, operaciones, "Probar conexión", vista previa y envío de prueba solo para GET) y el permiso global `connectorManage` (el seed no se lo da a ningún rol). Quedan los tramos 1b a 1f.

## 14. Estado del tramo 1b

Implementado: tabla `xplaya_outbound_call` (`database/migraciones/120b-cola-de-llamadas-salientes.sql`), acción `callConnector` (parser, validador y `ActionRunner`), `ConnectorOutbox` (solo encola, sin red), `OutboundDispatcher` y el comando `xplaya:connector:dispatch`. **Hay que agregar ese comando al cron, una vez por minuto**, junto a `xplaya:automation:run-scheduled`.

Cómo quedó, y dónde se apartó del diseño de arriba:

- En `params` y `onSuccess` el nombre va en `field` (igual que `set` de `createRecord`), no en `name`.
- La llave de idempotencia es el hash de `regla|entidad|registro|disparo|paso|conector|operación`; el mismo guardado, reintentado, no duplica la llamada. Se envía como cabecera `Idempotency-Key`.
- La cola guarda solo ruta y cuerpo ya armados; la credencial se agrega al enviar y no se guarda.
- Reclamo por fila (`UPDATE` condicional + `locked_until`) y reloj de la base de datos; no usa `Symfony Lock`, porque dos corridas simultáneas no pueden ganar la misma fila.
- El orden por conector y registro se mantiene con una columna `seq` autoincremental: una llamada no sale mientras haya una anterior sin terminar para el mismo registro.
- Temporal (408, 429, 5xx, sin respuesta): reintento a 1 min, 5 min, 15 min, 1 h, 6 h, 24 h (o el `Retry-After` si es mayor), hasta `max_attempts`. Otro 4xx: descartada de inmediato. Descartada, deja un comentario en el historial del registro.
- `onSuccess` se aplica como actor Sistema vía `DataAccess::update`; las fórmulas ven el registro, **no** la respuesta del otro sistema (queda para el tramo 1d).
- Un conector desactivado pausa sus llamadas (reintento cada 5 min, sin gastar intentos).
- Pendientes de este tramo, para 1c/1e: pantalla de la cola y retención de cuerpos (1c); botón de plantilla `callConnector` en el editor de reglas y Setup IA (1e). Mientras tanto la acción se escribe en el JSON de la regla.

## 15. Estado del tramo 1c

Implementado: pantalla `/admin/connectors/calls` (botón "Llamadas salientes" en la lista de conectores; solo `connectorManage` o administrador de plataforma) con filtro por estado y conector, paginación, detalle de ruta, cuerpo enviado, respuesta y error, enlace al registro de origen, y las acciones **Reenviar** (una llamada fallida o descartada vuelve a la cola con los intentos en cero) y **Descartar** (una llamada pendiente o esperando reintento, que ya no se enviará). Retención con `xplaya:connector:purge --days=90`: vacía cuerpo y respuesta de lo terminado hace más de N días (un `UPDATE`, la fila queda y se marca `purged_at`); una llamada vaciada ya no se puede reenviar. Migración `database/migraciones/120c-retencion-de-llamadas-salientes.sql` (más las etiquetas en inglés).

Fuera de diseño, dicho con franqueza: el cuerpo se muestra tal cual, **sin enmascarar** los campos marcados `personalData`. Se priorizó que quien administra conectores pueda diagnosticar; la protección es el permiso (solo `connectorManage`) y la retención. Enmascarar por campo exigiría guardar de qué campo salió cada valor del cuerpo y queda como mejora si hace falta. La retención es un parámetro del comando (`--days`), no una configuración en pantalla.

**Cron:** además de `xplaya:connector:dispatch` (cada minuto), agregar `php bin/console xplaya:connector:purge --days=90` una vez al día.

## 16. Estado del tramo 1d

Implementado: operaciones de tipo **lectura programada** (`pull`). Al crear una operación se elige "Envío" o "Lectura programada" (no se cambia después); la lectura lleva su `pull_config` en JSON, tal como en el §6. `Access/Connector/PullRunner.php` las corre desde el cron con `xplaya:connector:pull` (**una vez por minuto**), cada una con su propio horario (`CronScheduleCalculator`). Pantalla `/admin/connectors/pulls` (botón "Lecturas programadas" en la lista de conectores) con próxima lectura, cursor, las últimas cinco corridas y "Leer ahora". Migración `database/migraciones/120d-lecturas-programadas.sql` (dos tablas: horario/cursor e historial, más las etiquetas en inglés).

Cómo quedó, y dónde se afinó el diseño del §6:

- Una operación `pull` debe ser GET y no lleva parámetros ni cuerpo; una regla no puede nombrarla (el validador y la cola lo rechazan).
- El registro se busca por `externalIdField` con un filtro de igualdad de `DataAccess::list` y se crea o actualiza como actor Sistema; si ningún campo mapeado cambió, no se escribe y cuenta como "sin cambios". Un valor ausente o nulo en el otro sistema no pisa el campo local.
- `valueMap`: sin traducción, el campo no se escribe y cuenta como advertencia. Un valor que no es un dato simple (lista u objeto) también.
- Un elemento que falla se cuenta como error y se sigue con el resto. Una lectura que no obtiene respuesta, o recibe un código de error o un JSON ilegible, no cambia nada: el cursor no avanza y se reintenta en el siguiente momento del horario.
- `sinceParam`: el cursor es el instante (UTC, ISO 8601) en que empezó la última lectura completa; solo avanza si la lectura terminó sin error y sin quedar nada por leer.
- Topes: `maxPages` (máximo 100) y 5.000 elementos por corrida. Si la última página permitida aún traía elementos, la corrida queda marcada "quedó más por leer" y el cursor no avanza. Si el otro sistema ignora `pageParam` y repite la misma página, la lectura se detiene sola.
- Una lectura en curso se marca hasta 15 minutos, para que dos pasadas del cron no lean lo mismo a la vez ni una caída la deje bloqueada. El historial guarda las últimas 100 corridas por operación (las anteriores se ocultan, no se borran).
- Se lee como máximo 1 MB por respuesta; una respuesta más grande llega cortada y se informa como JSON ilegible (conviene paginar).

**Cron:** agregar `php bin/console xplaya:connector:pull` una vez por minuto, junto a los otros dos comandos de conectores.

## 17. Estado del tramo 1e

Implementado:

- **Editor de reglas:** fila "Otros sistemas" con la plantilla `callConnector` y su caja en el diagrama de flujo (`Resources/views/admin/automations/form.html.twig`).
- **Setup IA:** un plan puede incluir reglas con `callConnector`. La foto del esquema (`SchemaSnapshotBuilder`) trae ahora `connectors`: nombre, etiqueta, si está activo y, por operación de envío, código, etiqueta y parámetros. **Nunca** dirección, cabeceras ni credenciales, y las lecturas programadas no se ofrecen. `SetupPlanValidator` valida la regla contra los conectores reales (existen, activos, parámetros completos y sin sobrantes, V17). Un plan **no puede crear ni cambiar conectores**: eso sigue siendo de un administrador en pantalla, y el prompt (`prompt-contexto.md`, copia en `docs/setup-ia-contexto-xplaya.md`) manda a la IA a dejar como pendiente lo que pida hablar con un sistema que no esté listado.
- **Envío inmediato:** `Http/EventListener/SendQueuedCallsListener.php` escucha `kernel.terminate`; si la petición encoló llamadas, las envía en ese momento (hasta 8 segundos), después de entregada la respuesta. Se envía solo lo que el guardado confirmó, porque en modo atómico las filas existen únicamente si hubo commit. Si falla o se agota el tiempo, la llamada sigue en cola y la toma el cron. Con PHP-FPM la respuesta ya salió; con otros modos de PHP el servidor puede mantener la conexión abierta unos segundos mientras termina (el cron sigue siendo la red de seguridad, y las reglas programadas, que corren por consola, siempre esperan al cron).
- Migración `database/migraciones/120e-conectores-en-reglas-y-setup-ia.sql`: solo etiquetas en inglés, sin cambio de esquema.

## 18. Estado del tramo 1f

Implementado: `PUT /api/entities/{type}/external/{campo}/{valor}` (`Http/Controller/UpsertEntityByExternalIdController.php`). El otro sistema empuja el mismo elemento las veces que quiera: si ya existe un registro con ese valor en el campo, lo actualiza (200, `created: false`); si no, lo crea con ese valor (201, `created: true`). Sin migración ni cambio de esquema.

Reglas:

- El identificador va en la ruta; si el cuerpo trae el mismo campo con otro valor, se rechaza (400). El campo debe ser un campo de negocio de la entidad (no de sistema ni interno).
- Dos o más registros con el mismo valor son un conflicto (409), nunca una elección al azar. Conviene que el campo identificador sea único en la práctica.
- Todo pasa por `DataAccess` con el actor de la credencial de servicio: mismos permisos, fórmulas y reglas que un alta o edición normal.
- **Cuidado con el alcance de la credencial:** el registro se busca con los permisos de quien llama. Una credencial que no pueda leer el registro existente no lo encontraría y crearía un duplicado, así que la credencial usada para esto debe poder leer y escribir todos los registros de esa entidad.
- Ejemplo: `PUT /api/entities/Ticket/external/codigoExterno/TCK-1001` con `{"name": "Falla en acceso", "estado": "abierto"}`.

Con esto queda completa la Fase 1 de conectores (1a a 1f).
