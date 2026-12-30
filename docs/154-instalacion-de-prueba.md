# 154 — Instalación de prueba gratuita desde el sitio

Estado: **implementado en el repositorio, sin publicar ni probar contra el
hosting**. Qué hay y cómo se pone en marcha: `../xplaya-web/portal/README.md`. Lo que sigue
es el diseño; las diferencias con lo construido están en
[Estado de la implementación](#estado-de-la-implementación).

## Cambio del flujo: instalar sin generar el plan antes

Desde el 2026-12-30 el registro ya no genera ni ejecuta un plan. El paso 3
(«Instalar xPlaya para mi negocio») deja la solicitud en la fila; el
aprovisionador instala la instancia y guarda todas las respuestas, en un solo
texto, en `backend/var/setup-ia/instruction.txt`. Reemplaza lo descrito abajo
sobre el plan, la instancia plantilla y los reintentos.

En el motor:

- Al instalar queda `var/setup-ia/onboarding-pending`: la primera vez que un
  administrador abre el inicio ve `/admin/conectar-ia` (proveedor, modelo y
  clave). Puede omitirlo.
- Mientras no haya clave (ni en pantalla ni en el servidor) la barra superior
  muestra «Conectar tu IA».
- Setup IA muestra la instrucción cargada hasta que se ejecute un primer plan.
- La prueba ya no necesita nuestra clave de IA: cada persona ingresa la suya.

## Objetivo

Desde xplaya.net, una persona pide una prueba gratuita de 3 meses: deja sus
datos, describe su problema y recibe por correo el acceso a una instancia propia
en un subdominio, ya configurada con un plan de Setup IA.

Fuera de alcance por ahora: caducidad automática (se hace a mano) y cobro.

## Flujo propuesto

1. **Datos y administrador.** Nombre, correo, empresa, subdominio (sugerido a
   partir del nombre de la empresa), contraseña, aceptación de términos y
   privacidad.
2. **Verificación del correo.** Sin esto no se gasta nada.
3. **Necesidad.** El [formulario de perfilado](#formulario-de-perfilado-paso-3).
   Se arma la instrucción para Setup IA (máximo 4000 caracteres).
4. **Plan.** Se genera y se muestra un resumen en lenguaje de negocio, con lo
   que no se puede hacer (`noSoportado`). La persona confirma o ajusta el texto
   (máximo 2 reintentos).
5. **Creación.** Página de avance; al terminar llega un correo con el enlace al
   inicio de sesión.

Diferencias con la idea original: se verifica el correo antes de todo, y el plan
se genera **antes** de instalar (contra una instancia plantilla vacía, cuyo
esquema es igual al de una nueva). Así un requerimiento que no produce un plan
válido no crea base ni subdominio.

## Formulario de perfilado (paso 3)

Tres pantallas cortas, casi todas de marcar opciones, con una sola pregunta
abierta obligatoria. Meta: completarlo en unos 3 minutos.

### Pantalla A: tu negocio

| Pregunta | Respuesta |
|---|---|
| ¿A qué se dedica tu empresa? | Comercio, Servicios, Construcción, Salud, Educación, Manufactura, Transporte, Otro |
| ¿Cuántas personas usarán el sistema? | Solo yo, 2 a 5, 6 a 15, 16 o más |
| ¿Cómo lo llevas hoy? (varias) | Papel, Planillas, WhatsApp, Otro sistema, No lo registro |

### Pantalla B: lo que quieres resolver

| Pregunta | Respuesta |
|---|---|
| ¿Qué quieres ordenar? (hasta 3) | Clientes y ventas, Pedidos u órdenes de trabajo, Agenda y visitas, Inventario, Cobros y pagos, Tareas y seguimiento, Documentos, Otro |
| ¿Qué problema te quita más tiempo? (obligatoria) | Texto libre. Ejemplo visible: "Se me pierden los pedidos que llegan por mensaje y no sé cuáles están pagados" |
| ¿Qué datos anotas de cada cosa? (opcional) | Texto libre. "Si tienes una planilla, copia aquí los títulos de las columnas" |

### Pantalla C: para acompañarte (se puede saltar)

| Pregunta | Respuesta |
|---|---|
| ¿Para cuándo lo necesitas? | Lo antes posible, Este mes, Solo estoy explorando |
| ¿Quieres que alguien de Playa te ayude a implementarlo? | Sí, contáctenme; Por ahora no |
| Teléfono o WhatsApp | Solo si responde que sí |

### Uso de las respuestas

- **Plan:** la pantalla B y el rubro forman la instrucción de Setup IA. Lo que
  falte se corrige en el resumen del paso 4.
- **Seguimiento comercial:** usuarios, urgencia y pedido de ayuda se guardan en
  la solicitud y señalan a los candidatos al plan con soporte.
- **No se pide** RUT, dirección ni presupuesto.

## Precios y landing

Precios más IVA.

| Opción | Precio | Incluye |
|---|---|---|
| Prueba | Gratis, 3 meses | Instancia propia configurada, con todas sus características e IA con tope diario |
| Acceso | $ 9.990 mensual | Lo mismo que la prueba: alojamiento del sistema |
| Con acompañamiento | $ 39.990 mensual | Acceso más implementación y hasta 2 reuniones mensuales |
| On premise | Se evalúa caso a caso | Instalación en servidores del cliente |
| Adicional: IA incluida | Desde $ 20.000 mensual | Cerca de 3 millones de tokens de Claude (pauta) |

El soporte es el mismo en todos los planes. Sin el adicional, el cliente ingresa
su propia clave (Claude u OpenRouter) en Configuración. El motor no cuenta tokens:
el tope del adicional se controla en el proveedor, con una clave por cliente.

La landing del portal muestra estas opciones con un comparador, y la portada de
xplaya.net invita a la prueba con un aviso que lleva al portal. El cobro y el cambio de plan se gestionan a mano; el sistema
no los controla.

Antes de publicarla hay que definir cómo exporta sus datos quien no contrata (ver
  [Datos y retención](#datos-y-retención)).

## Registro de avances para análisis

Todo lo que se escribe en el formulario se guarda, se termine o no. Se envía a
una entidad nueva en gestion.playasoluciones.cl (se asume que es una instancia de
xPlaya) con la API: `PUT /api/entities/SolicitudPrueba/external/{campo}/{valor}`,
que crea o actualiza sin duplicar.

| Aspecto | Decisión |
|---|---|
| Cuándo se envía | Al salir de cada campo y al avanzar de paso |
| Identificador | Un código aleatorio por visita al formulario |
| Qué se envía | Respuestas, subdominio deseado, último paso alcanzado, estado y fechas |
| Qué no se envía | La contraseña ni su hash |
| Credencial | De servicio, solo en el servidor del portal, con permisos solo sobre esa entidad (crear, leer, editar) |
| Si gestión no responde | El portal guarda la copia y reintenta; el registro no se detiene |

El portal conserva su propia tabla para crear las instancias; la de gestión es
la copia de análisis. Las solicitudes sin terminar no se usan para escribir a la
persona.

## Usuarios en la prueba

Quien se registra recibe un **usuario administrador**, con todos los permisos que
existen. La única limitación es que **no puede crear más usuarios**.

Como el administrador tiene acceso a todo sin roles, no basta con quitarle un
permiso: el modo de prueba debe rechazar el alta en el motor, por cualquier vía
(pantalla, API, importación, reglas y Setup IA). Al pasar a un plan pagado se
apaga el modo de prueba.

## Datos y retención

Criterio: la política de privacidad de playaspa.cl y los respaldos del hosting.

| Dato | Se conserva |
|---|---|
| Solicitud sin contratación (terminada o no) | 12 meses desde el último contacto; luego se elimina o anonimiza |
| Cuenta de quien contrata | Vigencia más 1 año |
| Instancia de prueba que no se contrata | Hasta 2 meses después de terminada la prueba; luego se elimina |
| Respaldos del hosting | Hasta 2 meses |
| Registros técnicos | 12 meses |

Antes de publicar:

- El aviso va **en la primera pantalla, antes de escribir**: se guarda lo que se
  ingresa aunque no se termine, con qué fin y enlace a la política.
- Agregar a la política de playaspa.cl el tratamiento de la prueba gratuita y el
  proveedor de IA, que hoy no figura entre los destinatarios.
- Los datos que la persona cargue en su instancia son suyos; Playa actúa como
  encargada. Falta ofrecer la exportación antes de eliminar.
- La página de hosting publica respaldos con **un mes** de historial. Confirmar
  cuál plazo vale y dejar el mismo en todas partes.
- La página de xPlaya ("sin tarifa por usuario", "instalado en tu propio
  servidor") describe el servicio on premise y **no se cambia**. La modalidad
  alojada tiene su propia landing, con sus condiciones.

## Piezas

### Portal de registro (aplicación nueva, `portal/`)

Vive en `prueba.xplaya.net`, fuera del motor: ninguna instancia de cliente debe
llevar el registro ni las credenciales del hosting.

- Formulario por pasos, página de estado, correos.
- Envía los avances a gestion.playasoluciones.cl.
- Tabla de solicitudes con estado: `por_verificar`, `verificada`, `planificada`,
  `en_cola`, `creando`, `lista`, `requiere_revision`, `error`.
- Pantalla privada para el operador: listar, aprobar, reintentar, ver fecha de
  creación (para la caducidad manual).
- Guarda solo el hash de la contraseña, nunca el texto.

### Aprovisionador (cron, fuera de la web)

Pasos reanudables, cada uno registra su resultado:

1. Crear subdominio.
2. Crear base y usuario de base.
3. Copiar el paquete de la versión (con `vendor/` y assets ya compilados).
4. `xplaya:install`.
5. Ejecutar el plan.
6. Comprobar que el inicio de sesión responde por HTTPS (el certificado del
   subdominio puede tardar).
7. Enviar el correo.

Si el plan falla a medias, la solicitud queda en `requiere_revision` y no se
envía el acceso; se avisa al operador.

Un único cron recorre las instancias y ejecuta sus comandos periódicos
(reglas programadas, avisos, conectores, archivos).

### Cambios en el motor

| Cambio | Por qué |
|---|---|
| `xplaya:install` acepta el hash de la contraseña | El portal no guarda la clave |
| Comandos `xplaya:setup-ia:generate` y `:run` | Hoy Setup IA solo existe en pantalla |
| Modo de prueba (`XPLAYA_TRIAL=1`) | Sin alta de usuarios; ver también riesgos |
| Recuperación de contraseña por correo | No existe; quien la olvide queda fuera |

### Sitio

Aviso de la prueba en xplaya.net. La landing de precios, la política de privacidad
y los términos de la prueba están en el portal.

## Riesgos y límites de la prueba

El usuario de prueba es administrador de una instancia que corre en tu hosting.

- **Conectores:** un administrador puede declarar uno hacia la red interna del
  servidor. En modo de prueba solo se permiten destinos públicos.
- **Correo compartido:** las reglas pueden enviar correos; un abuso deja en
  lista negra la cuenta que usan todas las pruebas. Tope diario por instancia y
  cuenta distinta de la de producción.
- **Clave de IA:** queda en cada instancia. Tope de generaciones por instancia y
  una clave propia para pruebas, con límite de gasto.
- **Registros automáticos:** verificación de correo, campo trampa, límite por IP
  y máximo de pruebas activas.
- **Aislamiento:** las instancias comparten cuenta cPanel. Lo recomendable es
  una cuenta separada de la de clientes reales: el token que crea bases y
  subdominios controla la cuenta completa.
- **Datos personales (Ley 21.719):** consentimiento explícito e informar que la
  descripción del problema se envía a un proveedor de IA.

## Entregas

0. **Comprobar el hosting** (condiciona el resto): token de API de cPanel, cron,
   PHP por consola, límite de bases y subdominios, disco por instancia, raíz de
   documento del subdominio y tiempo del certificado.
1. Motor: instalación con hash y comandos de Setup IA.
2. Aprovisionador por consola, probado con una solicitud escrita a mano.
3. Portal por pasos, verificación, correos y entidad `SolicitudPrueba` en
   gestión.
4. Modo de prueba y recuperación de contraseña.
5. Landing de precios, términos y prueba de punta a punta.

## Pendiente de decidir

- Aprobación manual de cada solicitud o creación automática.
- Cuenta cPanel separada o la actual.
- Nombre del portal y de los subdominios (reservados: `www`, `web`, `demo`,
  `santora`, `mail`, `prueba`).

La clave de la cuenta de correo se escribe directamente en el `.env.local` del
servidor, no en el chat ni en el repositorio.

## Estado de la implementación

| Pieza | Dónde |
|---|---|
| Modo de prueba (`XPLAYA_TRIAL=1`): un solo usuario, conectores solo públicos, sin almacenamiento externo, tope diario de 50 correos y 20 consultas a la IA | `Access/Trial/TrialMode.php` |
| Recuperación de contraseña (`database/migraciones/154-recuperacion-de-contrasena.sql`) | `Access/Password/PasswordRecovery.php` |
| Instalación con hash (`XPLAYA_ADMIN_PASSWORD_HASH`) | `Command/InstallCommand.php` |
| `xplaya:setup-ia:generate` y `:run` | `Command/SetupIa*Command.php` |
| Portal, aprovisionador y crons | `../xplaya-web/portal/` |
| Entidad `SolicitudPrueba` | `../xplaya-web/portal/gestion/plan-solicitud-prueba.json` |
| Landing y comparador de planes | `../xplaya-web/portal/views/landing.php` |
| Aviso de la prueba en xplaya.net (al minuto) | `../xplaya-web/index.html` |

Decisiones tomadas al construir, cambiables:

- Cada solicitud espera aprobación (`auto_approve` en `false`).
- Se usa la cuenta cPanel que se configure; el portal va en `prueba.xplaya.net`.

Falta, y requiere el hosting: token de API de cPanel, cuenta de correo, clave de
IA de prueba, paquete de la versión, instancia plantilla y una corrida completa.
Los textos de privacidad y términos son un borrador para revisar.

