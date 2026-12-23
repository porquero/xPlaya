# Canales de Meta: guía de configuración

Con esta guía conectas los formularios de anuncios, Messenger e Instagram de un negocio con xPlaya. No necesitas saber programar, pero sí ser administrador en xPlaya y tener **control total** de la página de Facebook.

> Meta cambia a menudo los nombres de sus menús. Si algo no aparece igual, busca el nombre más parecido. Lo marcado con **(por confirmar)** no está claro en su documentación o no lo hemos probado.

## Antes de empezar

- Una página de Facebook del negocio y el portafolio comercial (Meta Business) al que pertenece.
- Si usarás Instagram: una cuenta profesional vinculada a esa página.
- Una dirección de xPlaya con `https`.
- Una política de privacidad y una página de eliminación de datos publicadas (hay plantillas al final).
- Una clave de IA guardada en **Configuración general**, si el asistente va a responder mensajes.

Si el negocio es de un cliente, envíale primero la [solicitud de accesos](#plantilla-solicitud-de-accesos).

## 1. Crear la aplicación

1. Entra a <https://developers.facebook.com/apps> y elige **Crear app**.
2. Asocia la app al portafolio comercial del negocio.
3. En los casos de uso, elige los de **captar clientes potenciales con anuncios**, **mensajes de Messenger** y, si corresponde, **mensajes de Instagram**. Los nombres exactos cambian; elige los que hablen de eso.
4. En **Configuración de la app → Básica** completa: nombre visible, correo de contacto, categoría, ícono, propósito de la app, URL de la política de privacidad, URL de las condiciones del servicio y URL de instrucciones para eliminar datos.
5. Copia el **Secreto de la aplicación** (App secret). Lo pegarás en xPlaya.

## 2. Usuario del sistema y activos

El usuario del sistema es una cuenta que no es de ninguna persona. Así la conexión no se cae si alguien deja el negocio o cambia su clave.

1. En la **Configuración del negocio** de Meta, ve a **Usuarios → Usuarios del sistema** y agrega uno.
2. Pulsa **Asignar activos** y dale control total de la **página**, la **app** y, si corresponde, la **cuenta de Instagram**.

## 3. Generar el token

1. En el mismo usuario del sistema, elige **Generar token** y selecciona tu app.
2. Si puedes elegir la duración, elige **que no caduque**. Algunos negocios solo permiten tokens con vencimiento: en ese caso anota la fecha para renovarlo.
3. Marca estos permisos:
   - `leads_retrieval`
   - `pages_messaging`
   - `pages_show_list`
   - `pages_read_engagement`
   - `pages_manage_metadata`
   - `pages_manage_ads`
   - `business_management`
   - Para Instagram: `instagram_basic` e `instagram_manage_messages`
4. Guarda el token en un lugar seguro. No lo envíes por correo ni chat.

Para revisar los permisos usa el [depurador de tokens](https://developers.facebook.com/tools/debug/accesstoken/). Consultar `me/permissions` puede devolver una lista vacía para un usuario del sistema.

### Obtener el token de la página

xPlaya usa el **token de página**, no el del usuario del sistema.

1. Abre el [Explorador de la API Graph](https://developers.facebook.com/tools/explorer/) y elige tu app.
2. Pega el token del usuario del sistema.
3. Consulta `me/accounts`.
4. En la respuesta, busca tu página y copia su `access_token` y su `id`.

## 4. Configurar xPlaya

En **Administración → Canales**:

1. Pega el **Secreto de la aplicación** y el **Token de página**. Después de guardar no se vuelven a mostrar.
2. Marca **Habilitado** y guarda.
3. Deja a mano la **Dirección del webhook** y el **Token de verificación**.

En **Canales → Formularios de anuncios**:

1. Pulsa **Preparar Lead**. Crea la entidad `Lead` (o completa la que tengas), la credencial con la que se escriben los registros y el mapeo.
2. Revisa el mapeo. Si tus formularios tienen preguntas propias, escríbelas en **Preguntas de tus formularios** y elige en qué campo se guarda cada una.

En **Canales → Agente de mensajes**:

1. Completa la plantilla de instrucciones y borra lo que no aplique. El asistente solo sabe lo que escribas ahí.
2. Elige a quién avisar cuando derive.
3. Revisa el **Modelo**. Con OpenRouter se escribe como `proveedor/modelo`. Para datos de clientes reales, revisa las condiciones del modelo: algunos gratuitos pueden guardar lo que reciben.

### Tareas automáticas del servidor

Pide a quien administre el hosting que programe estas tareas (cron), cambiando la ruta:

```
* * * * *  php /ruta/backend/bin/console xplaya:channel:process
* * * * *  php /ruta/backend/bin/console xplaya:notification:send
30 3 * * * php /ruta/backend/bin/console xplaya:channel:purge --days=90
```

La primera procesa lo que quede pendiente, la segunda envía los avisos por correo y la tercera vacía los mensajes antiguos.

## 5. Conectar el webhook y suscribir la página

El webhook es la dirección a la que Meta avisa cuando llega algo.

1. En tu app de Meta, abre **Webhooks** (o la configuración de Messenger).
2. Pega la **Dirección del webhook** y el **Token de verificación** de xPlaya, y verifica.
3. Suscribe el objeto **Page** a los campos `leadgen` y `messages`.
4. Para Instagram, suscribe el objeto **Instagram** al campo `messages`.
5. **Suscribe la página** (este paso se olvida mucho). En el Explorador de la API Graph, con el **token de página**, envía por `POST`:

```
ID_DE_LA_PAGINA/subscribed_apps?subscribed_fields=leadgen,messages
```

La respuesta debe decir `"success": true`.

No uses el campo *Continued Flow URL* de los formularios: no es un webhook.

## 6. Publicar la aplicación

Publica la app con **Publicar** (*Go live*). Sin publicar, los formularios de prueba pueden quedar en `pending` y no llegar.

¿Hace falta revisión de la app o verificación del negocio?

- **App y página del mismo negocio:** en principio basta el acceso estándar, sin revisión. **(por confirmar** para leads y mensajes en cada caso)
- **Personas sin rol en la app** o datos de **otro negocio** (una agencia con la página de su cliente): Meta pide acceso avanzado, revisión de la app y verificación del negocio.
- **Mensajes de clientes reales:** son personas sin rol en la app. Comprueba en el panel de la app si tus permisos de mensajes exigen acceso avanzado antes de prometer una fecha.

Si Meta pide revisión, tendrás que explicar para qué usas cada permiso y grabar la pantalla mostrando el uso.

## 7. Vincular Instagram

1. La cuenta de Instagram debe ser profesional (empresa o creador).
2. Vincúlala a la página desde la configuración de la página o del portafolio comercial.
3. En la app de Instagram, permite el acceso a los mensajes desde herramientas conectadas (en la configuración de mensajes). **(por confirmar** el nombre exacto de la opción)
4. Asigna la cuenta al usuario del sistema y vuelve a generar el token con los permisos de Instagram.

## 8. Probar

### Formularios

1. En **Formularios de anuncios → Probar**, usa respuestas de ejemplo. Sin marcar **Guardar el registro**, solo muestra qué se guardaría. No depende de Meta.
2. Luego usa la [herramienta de pruebas de Lead Ads](https://developers.facebook.com/tools/lead-ads-testing) con la app publicada.
3. Revisa en **Canales → Últimos eventos recibidos** y en el registro creado.
4. Si el evento no llega pero tienes el `leadgen_id`, pruébalo en **Probar** con «Un formulario real».

### Conversaciones

1. En **Agente de mensajes → Probar**, escribe un mensaje de ejemplo. Consulta a la IA, pero no envía ni guarda nada.
2. Escribe a la página desde una cuenta que tenga un rol en la app.
3. Revisa la respuesta, el registro y la lista de **Conversaciones**.
4. Pide hablar con una persona: la conversación debe quedar en **Una persona** y debe llegar el aviso. Para que el asistente vuelva a responder, pulsa **Reactivar asistente**.

## Datos personales

En **Canales → Datos personales** puedes buscar por teléfono, correo o identificador externo:

- **Anonimizar:** borra los mensajes y los datos de la persona, y conserva el registro sin identificarla.
- **Borrar:** además quita el registro.

Las dos acciones son definitivas. No alcanzan lo que ya se haya copiado a otros sistemas, los correos enviados, los respaldos, la conversación en la bandeja de Meta ni los registros creados a mano. Atiende eso aparte.

## Errores frecuentes

| Qué ves | Causa probable | Qué hacer |
|---|---|---|
| Meta no verifica el webhook | El módulo está deshabilitado o el token de verificación no coincide | Marca **Habilitado** y copia de nuevo el token |
| No llega ningún evento | La página no está suscrita o la app no está publicada | Repite el paso 5.5 y el paso 6 |
| Meta manda avisos pero xPlaya los rechaza | El secreto de la aplicación está mal | Vuelve a copiarlo y guardarlo |
| El formulario de prueba queda en `pending` | App sin publicar, o la página no está suscrita | Publica y suscribe la página |
| Los eventos quedan pendientes | Falta una tarea cron, el destino, las instrucciones o el token de página | Revisa el punto 4 |
| «Meta respondió… código de error 190» | El token venció o se revocó | Genera otro y guárdalo |
| «Meta respondió… código de error 10 o 200» | Faltan permisos o activos | Revisa el paso 2 y el 3 |
| «Meta respondió… código de error 551» | La persona no puede recibir mensajes ahora | Contáctala por otro medio |
| «Pasaron 24 horas del mensaje» | Meta solo permite responder dentro de 24 horas | Contesta desde la bandeja de Meta |
| «La IA no devolvió una respuesta válida» | El modelo elegido no respeta el formato | Cambia de modelo |
| «El proveedor de IA respondió con error» | Clave, saldo o nombre del modelo | Revisa **Configuración general** y el modelo del agente |
| «La credencial no puede…» | El rol de la credencial no tiene permisos | Usa **Preparar Lead** o revisa **Permisos** |

---

## Plantillas

Son un punto de partida, no asesoría legal. Completa lo que está entre corchetes y pide que las revise quien vea los temas legales del negocio.

### Plantilla: solicitud de accesos

> Hola, [nombre]:
>
> Para conectar los formularios y mensajes de [nombre del negocio] con nuestro sistema necesitamos:
>
> 1. Acceso como socio al portafolio comercial [nombre o ID del portafolio], con control total de la página [nombre de la página].
> 2. La cuenta de Instagram [usuario] vinculada a esa página, en modo profesional. (Si no usas Instagram, omite este punto.)
> 3. Que aceptes las invitaciones que lleguen de Meta a [correo].
>
> No nos envíes contraseñas. Los accesos se comparten desde la configuración del negocio de Meta y puedes retirarlos cuando quieras.
>
> Saludos,
> [tu nombre]

### Plantilla: política de privacidad

> # Política de privacidad de [nombre del negocio]
>
> Última actualización: [fecha]
>
> **Responsable:** [razón social], RUT [RUT], con domicilio en [dirección]. Contacto para temas de datos: [correo].
>
> **Qué datos tratamos:** los que nos entregas en nuestros formularios de anuncios y en tus mensajes por Messenger o Instagram, como tu nombre, teléfono, correo, lo que nos consultas y la campaña desde la que llegaste, además de un identificador que entrega Meta.
>
> **Para qué:** responder tu consulta, contactarte y hacer seguimiento de tu solicitud.
>
> **Base legal:** tu consentimiento al enviar el formulario o escribirnos, y las gestiones previas a un contrato que nos pidas. Tratamos tus datos conforme a la Ley 19.628, modificada por la Ley 21.719.
>
> **Responde una inteligencia artificial:** los mensajes por Messenger e Instagram pueden ser respondidos por un asistente automático. Puedes pedir en cualquier momento que te atienda una persona.
>
> **Quiénes tratan tus datos por encargo nuestro:**
> - Meta Platforms (Facebook, Instagram y Messenger).
> - [proveedor de IA: Anthropic u OpenRouter y el proveedor del modelo elegido], que procesa el texto de la conversación para redactar respuestas.
> - [proveedor de alojamiento], donde se guardan los datos.
>
> Algunos de ellos pueden tratar datos fuera de Chile.
>
> **Cuánto tiempo:** los mensajes se vacían de nuestro sistema a los [90] días. Los datos de contacto se conservan [plazo] o hasta que pidas eliminarlos.
>
> **Tus derechos:** puedes pedir acceso, rectificación, supresión, oposición, portabilidad y bloqueo de tus datos, y retirar tu consentimiento, escribiendo a [correo]. Responderemos dentro de los plazos legales. También puedes reclamar ante la Agencia de Protección de Datos Personales.
>
> No pedimos por mensaje documentos de identidad, datos de tarjetas ni claves. No los envíes.

### Plantilla: eliminación de datos

Publícala en una dirección propia y ponla en la app como **URL de instrucciones**.

> # Cómo eliminar tus datos de [nombre del negocio]
>
> 1. Escribe a [correo] con el asunto «Eliminar mis datos».
> 2. Indica el teléfono o el correo que usaste, o desde qué cuenta de Facebook o Instagram nos escribiste.
> 3. Podemos pedirte que confirmes que eres tú.
> 4. Borraremos o anonimizaremos tus datos y mensajes, y te avisaremos en un máximo de [plazo].
>
> Podemos conservar lo que la ley nos obligue a guardar, y los respaldos se eliminan según su ciclo normal. La conversación que tengas en Facebook o Instagram se gestiona desde esas aplicaciones.
