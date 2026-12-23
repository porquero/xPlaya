# 142 — Diseño: canales Meta (formularios de anuncios, Messenger e Instagram)

> **Estado: borrador para aprobar. No hay nada implementado.**
> Migración reservada: `database/migraciones/142-canales-meta.sql` (135 a 141 ya están usadas).

## 1. Para qué

Recibir los formularios de Lead Ads y los mensajes de Messenger e Instagram, responder con IA y guardar todo como registros de una entidad elegida por el administrador. Reemplaza un flujo externo, que queda como referencia y no se migra.

## 2. Qué se reutiliza

| Pieza existente | Uso |
|---|---|
| `SecretCipherInterface` | App secret y token de página, cifrados y de solo escritura |
| `HttpCallerInterface` | Llamadas a Graph API (red pública, sin redirecciones, anfitrión fijo) |
| Patrón de cola de conectores (reclamo por fila, `locked_until`, reintentos) y `kernel.terminate` | Cola de eventos, sin procesos permanentes |
| Proveedor y clave de IA ya configurados | El agente; con modelo y esfuerzo propios |
| Avisos (`Access/Notification`) | Avisar a una persona cuando derive |
| `DataAccess` con el usuario de la credencial de servicio | Toda lectura y escritura de registros |
| `DataPrivacy` | Anonimizar el registro (hoy no tiene pantalla: este módulo le da la primera) |

## 3. Piezas nuevas por capa

- `Access/Channel/`: firma, lectura del evento, mapeo, teléfono, respuesta del agente, procesador. PHP puro.
- `Access/Contract/`: `ChannelGatewayInterface`, `AgentCompletionInterface` (modelo y esfuerzo por llamada).
- `Infrastructure/Persistence/PdoChannelGateway` (en `ConnectionIsolationPass::ALLOWED`) e `Infrastructure/Ai/`.
- `Admin/ChannelAdministrator`: guarda y valida la configuración.
- `Http/`: `/webhooks/meta` y pantallas `/admin/channels` (solo `ROLE_ADMIN`).
- `Command/`: `xplaya:channel:process` (cada minuto) y `xplaya:channel:purge --days=90` (diario).

Tablas: `xplaya_channel_setting` (una fila), `xplaya_channel_event` (cola, clave externa única), `xplaya_channel_conversation` (una por persona: registro, estado, bloqueo) y `xplaya_channel_message` (historial).

## 4. Comportamiento y decisiones

- **Webhook:** deshabilitado responde 404. `GET` compara el token de verificación. `POST` valida `X-Hub-Signature-256` sobre el cuerpo crudo, encola y responde 200. Meta espera respuesta en 5 segundos o menos.
- **Duplicados:** clave única `leadgen:{id}` o `msg:{mid}`.
- **Orden y concurrencia:** Meta no garantiza el orden. Se bloquea por persona y se ordena por la marca de tiempo del evento.
- **Registro:** se busca por el campo identificador externo. Una actualización no escribe vacíos. `estado` se pone en «nuevo» solo al crear; derivar lo cambia solo si seguía en «nuevo».
- **Credencial de servicio:** al guardar se comprueba que pueda leer, crear y editar la entidad. Debe leer todos sus registros o habrá duplicados.
- **Mapeo:** se valida contra campos y valores de lista reales. Se avisa si un campo requerido de la entidad no lo llena nada.
- **Teléfono:** código de país configurable (56 por defecto).
- **Campaña:** `campaign_name` y `ad_name` se piden aparte y, si Meta los niega, el lead se guarda igual.
- **Agente:** recibe los últimos 12 mensajes. Salida con esquema JSON y validación propia. Solo puede llenar nombre, teléfono, correo, detalle, resumen y los campos asignados a tus preguntas; nunca identificador, origen ni estado, así que un mensaje malicioso no puede tocar otra cosa. JSON inválido: no guarda datos y deriva.
- **Modelo:** `claude-haiku-5-5` con esfuerzo `low` por defecto, ambos editables. Haiku 5.5 admite esfuerzo y salida estructurada. No se envían otros parámetros de muestreo.
- **Ventana:** solo se responde dentro de las 24 horas del último mensaje. No se usa la etiqueta de agente humano: es para respuestas manuales.
- **Aviso de automatización:** la primera respuesta antepone un texto editable que dice que responde un asistente automático.
- **Derivación (propuesta):** se avisa a la persona elegida y el agente **deja de responder** a ese contacto hasta que alguien pulse «Reactivar agente».
- **Tope diario:** por instancia. Al alcanzarlo se deriva sin llamar a la IA.
- **Probar:** evento de ejemplo (sin Meta) o `leadgen_id` (consulta a Meta). Por defecto solo muestra qué se guardaría; un mensaje de prueba nunca se envía.
- **Registros del sistema:** sin tokens ni texto de mensajes; los errores llevan código y causa.

## 5. Datos personales

Desde la conversación, «Borrar datos de esta persona» vacía mensajes y eventos y anonimiza el registro (exige el permiso `dataPrivacy`). El identificador externo (`fb_…`, `ig_…`) conviene marcarlo como dato personal. La purga por antigüedad vacía contenidos con `UPDATE`; nunca `DELETE`.

## 6. Fases

| Fase | Contenido | Queda funcionando |
|---|---|---|
| 1 | Migración, pantalla «Canales», secretos, webhook, firma, cola, comando, lista de eventos con reintento, etiquetas | Meta verifica el webhook y los eventos quedan registrados |
| 2 | Lead Ads, mapeo y botón «Probar» | Los formularios llegan como registros |
| 3 | Conversaciones, agente, envío, derivación y avisos | Messenger e Instagram respondidos |
| 4 | Borrado y purga, `docs/wiki-canales-meta.md` con sus plantillas | Listo para un cliente |

Cada fase trae sus pruebas: firma, verificación, módulo deshabilitado y duplicados (1); mapeo (2); JSON inválido (3); purga (4). La wiki incluye el comando de cron.

## 7. Meta: qué está comprobado (documentación oficial, diciembre 2026)

| Punto | Estado |
|---|---|
| Publicar la app es obligatorio para recibir webhooks de Instagram, y Meta lo lista como requisito para Messenger | Comprobado |
| Responder exige token de página | Comprobado |
| Sin revisión de la app solo se atiende a personas con rol en ella | Comprobado en la página de webhooks; la vista general de Messenger dice que para la página propia no hace falta revisión. **Contradicción sin resolver** |
| El acceso avanzado exige verificar el negocio | Comprobado |
| Instagram pide `instagram_basic`, `instagram_manage_messages` y `pages_manage_metadata`, además de cuenta profesional | Comprobado. El token actual no tiene los dos primeros |
| Los campos de anuncio y campaña exigen `ads_management` | Comprobado para identificadores; `campaign_name` no aparece documentado. El token actual no lo tiene |
| Ventana de 24 horas; informar que responde un sistema cuando la ley lo exija | Comprobado |
| Tras 1 hora de entregas fallidas Meta desactiva la suscripción | Comprobado. Deshabilitar el módulo (404) la provoca: hay que volver a suscribir |
| Versión de Graph API | La guía de versiones muestra v27.0 (copia en caché); se propone como valor por defecto |
| Ajuste «permitir acceso a mensajes» en Instagram y suscripción propia de Instagram | **Sin comprobar** |

Fuentes: [webhooks](https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks), [vista general de Messenger](https://developers.facebook.com/documentation/business-messaging/messenger-platform/overview), [webhooks de Instagram](https://developers.facebook.com/documentation/business-messaging/instagram-messaging/webhooks), [niveles de acceso](https://developers.facebook.com/docs/graph-api/overview/access-levels), [política de Messenger](https://developers.facebook.com/docs/messenger-platform/policy/policy-overview), [obtener leads](https://developers.facebook.com/docs/marketing-api/guides/lead-ads/retrieving), [versiones](https://developers.facebook.com/docs/graph-api/guides/versioning).

## Estado de la fase 1

Construida: migración, pantalla «Canales», secretos cifrados, webhook con firma,
cola, comando de cron, lista de eventos con reintento, etiquetas y pruebas.

- Todavía no hay ningún procesador de eventos: lo que llega queda «Pendiente» y
  se procesa cuando existan las fases 2 (formularios) y 3 (mensajes). Un evento
  se identifica al procesador por la etiqueta `xplaya.channel_handler`.
- La credencial de servicio, la entidad de destino, el mapeo y el agente se
  agregan a la pantalla en las fases 2 y 3, cada una con su migración (142b, 142c).
- Verificado: pruebas unitarias, `deptrac`, el esquema y la migración en un
  MySQL desechable, y la pantalla y el webhook en local contra esa base.
  No se probó contra Meta ni contra MariaDB, ni se revisó la pantalla a la vista.

## Estado de la fase 2

Construida: configuración de formularios en `/admin/channels/leads`, procesador
de `leadgen`, botón «Probar» y migración 142b.

- Los eventos esperan en la cola mientras falten el mapeo o el token de página.
- El identificador externo de un lead es `lead_{leadgen_id}`.
- La credencial debe leer todos los registros (alcance «todo»), crear y editar.
- Los datos fijos son los de cualquier rubro (nombre, teléfono, correo, detalle,
  campaña, origen, estado y resumen). Cada pregunta propia del formulario se
  asigna directamente a un campo de la entidad.
- Solo reciben datos los campos de texto, texto largo y lista no calculados. Una
  respuesta que no cabe en su campo (correo inválido, valor fuera de la lista,
  patrón que no coincide) se deja solo en el detalle.
- Sin permiso de anuncios, campaña y anuncio quedan vacíos y el lead se guarda igual.
- El resumen se mapea aquí, pero lo llenará el agente en la fase 3.
- Verificado en local con un MySQL desechable: guardar la configuración, simular,
  crear el registro y actualizarlo sin duplicar. La lectura desde Meta solo está
  probada con respuestas simuladas.

## Estado de la fase 3

Construida: pantalla `/admin/channels/agent`, conversaciones, agente, envío,
derivación, avisos y migración 142c.

- Los mensajes usan el mismo destino, mapeo y preguntas propias que los formularios.
- Los mensajes esperan en la cola mientras falten las instrucciones, el destino o el token de página.
- Modelo y esfuerzo propios (`claude-haiku-5-5`, `low`), con salida estructurada. Con OpenRouter no se envía el esquema ni el esfuerzo; la respuesta se valida igual.
- Se deriva si la IA lo pide, si su respuesta no es válida, al llegar al tope diario, fuera de las 24 horas o si no queda cómo resolverlo. Derivada, el asistente calla hasta «Reactivar asistente».
- Con JSON inválido no se guarda ningún dato: el registro queda solo con origen y estado.
- El nombre de la persona no se pide a Meta: lo pregunta el agente.
- Las conversaciones guardan texto de mensajes; su borrado y purga son la fase 4.
- Sin comprobar: envío real por Meta y llamada real a la IA.

## Preparación automática de Lead

En `/admin/channels/leads`, mientras la configuración esté incompleta, el botón «Preparar Lead» deja todo listo:

- Crea la entidad `Lead`, o completa la que ya exista (por nombre o etiqueta «Lead»/«Leads»).
- Reutiliza los campos existentes por nombre, etiqueta o formato (teléfono, correo) y agrega solo los que falten; no borra ni cambia ninguno.
- Completa los valores de las listas de origen y estado.
- Crea la credencial «Canales Meta» (sin token: nadie puede entrar con ella) y un rol con ese nombre que ve, crea y edita esos registros, sin borrar.
- Guarda el destino y el mapeo. Se puede repetir sin efectos.

## Plantilla de instrucciones

El cuadro parte con una plantilla en Markdown. Sin cambios cuenta como vacío y no se guarda con campos `[completa: …]` pendientes. La pantalla muestra, solo para leer, el proveedor y modelo de Configuración general. El agente no consulta registros: solo sabe lo que dicen las instrucciones.

## Estado de la fase 4

- `/admin/channels/privacy` («Datos personales»): anonimizar o borrar por persona o conversación. Anonimizar usa `DataPrivacy` (queda auditado) tras marcar como personales los campos que escribe el módulo; vacía mensajes, identificador y eventos.
- `xplaya:channel:purge --days=90` (cron diario) vacía eventos terminados, mensajes y conversaciones antiguas; los registros se conservan.
- Guía para quien configura: `docs/wiki-canales-meta.md`. Lo marcado «por confirmar» allí no está resuelto en la documentación de Meta.
- Sin borrado físico (se vacía el contenido); las llaves de deduplicación se conservan.

