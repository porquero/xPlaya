# Setup IA, ronda 5: banco de pruebas para afinar el prompt

Objetivo: medir cuántos planes pasan la validación **al primer intento** y ajustar
el texto del prompt según los fallos más frecuentes. No se agrega funcionalidad.
La llamada a la IA se hace desde la pantalla de Setup IA, con la clave del
servidor; los resultados se pegan en la conversación para analizarlos.

## Cómo se mide cada caso

Se mira la alerta que aparece bajo el botón "Generar plan con IA":

| Resultado | Cómo se ve | Cuenta como |
|---|---|---|
| Primer intento | Alerta verde "Plan generado. Revísalo en el paso 2…" | Acierto |
| Con reintento | Alerta verde que añade "(la IA corrigió su primer intento)" | Acierto tras corrección |
| Fallo | Alerta amarilla "La IA no logró un plan válido tras 2 intento(s)…" con la lista de problemas | Fallo |

Métrica principal: casos en «Primer intento» sobre el total. Meta de partida:
al menos 6 de 8. Un plan verde también se revisa a ojo, porque válido no
significa bueno (ver "Calidad" más abajo).

## Qué pegar por cada caso

1. Proveedor y modelo usados (`AI_PROVIDER` y el modelo configurado).
2. La instrucción exacta.
3. El plan completo del paso 2.
4. El texto de la alerta; si es amarilla, también la lista de problemas con sus
   códigos (V1 a V16).
5. Si ejecutaste el plan, cómo terminó (completo o en qué operación se detuvo).

Cada caso se corre sobre una base limpia, salvo el caso 3, que parte de lo que
dejó el caso 1.

## Casos propuestos (5)

Cada uno apunta a una parte distinta del contrato. Las instrucciones están
escritas como las escribiría una persona que no conoce xPlaya.

**Caso 1: clínica (relaciones, lista de opciones, moneda).**
«Necesito llevar el control de una clínica pequeña: pacientes, profesionales y
citas. Cada cita pertenece a un paciente y a un profesional, tiene fecha y hora,
un estado (agendada, atendida o cancelada) y el valor de la consulta.»
Debería aparecer: tres entidades, dos relaciones uno a muchos, un campo de
opciones con tres valores, un campo de moneda y el módulo en el menú.

**Caso 2: taller mecánico (líneas de detalle, fórmula, límite del sistema).**
«Para un taller mecánico: clientes, los vehículos de cada cliente, las órdenes de
trabajo de cada vehículo y los repuestos usados en cada orden, con cantidad y
precio. Quiero ver el total de cada orden.»
Es el caso más exigente. Los repuestos con cantidad piden una entidad de línea
entre la orden y el repuesto, y el total por suma de líneas puede no estar
soportado: lo correcto es declararlo en `noSoportado` con una alternativa, sin
inventar una operación ni una fórmula que el sistema no entiende.

**Caso 3: modificar lo existente (campos obligatorios, sin módulo nuevo).**
Se corre después de ejecutar el caso 1.
«A los pacientes agrégales RUT, teléfono y fecha de nacimiento. El RUT debe ser
obligatorio y quiero marcar si el paciente está activo o inactivo.»
Debería aparecer: solo `addField`, `setFieldRequired` y las opciones de estado
sobre `Paciente`, sin crear entidades y sin declarar `modulo`. Prueba que la IA
reconoce lo que ya existe en la foto del esquema.

**Caso 4: pedido con cosas que el sistema no hace.**
«Quiero un sistema de reservas de salas de reunión. Debe avisar por correo cuando
se acerque la hora y no dejar reservar la misma sala dos veces en el mismo
horario.»
Debería aparecer: entidades de Sala y Reserva con su relación, y los avisos por
correo y el bloqueo de choques de horario en `noSoportado`, con una alternativa
realista para cada uno.

**Caso 5: nombres que chocan con el sistema.**
«Quiero catalogar mis productos con etiquetas y categorías, y que un producto
pueda tener varias etiquetas.»
«Etiqueta» coincide con una tabla que ya usa el sistema (`label`). Prueba que la
IA elige otro nombre de tabla y que la relación muchos a muchos usa una tabla
intermedia propia. Si falla aquí, el problema está en el bloque de contexto y no
en el validador, que ya detecta la colisión.

**Caso 6, opcional: pedido demasiado grande.**
«Un ERP completo para una empresa constructora: proyectos, presupuestos,
subcontratistas, compras, bodega, personal, asistencia, facturación y reportes.»
Debería acotar el alcance a un máximo de 10 entidades nuevas y 60 operaciones,
y dejar el resto en `supuestos` o `noSoportado`.

## Casos reales (3)

Se agregan tres requerimientos reales de Playa o de clientes, tal como los
escribirías en la pantalla. Cuanto menos pulidos estén, más información dan.

| # | Requerimiento real |
|---|---|
| 7 | Un cliente automotora que además tiene un lubricentro para hacer mantención a los vehículos necesita un sistema de gestión de inventario y actividades relacionadas. Elabora un módulo para administrar este tipo de negocio. |
| 8 | Elabora un módulo para administrar campañas de venta a clientes, con la posibilidad de crear campañas de WhatsApp con mensajes programados. El módulo se debe conectar a un servicio local n8n que se encargará de enviar los mensajes. El sistema debe funcionar de forma automática luego que el usuario configura la campaña. |
| 9 | Elabora un módulo para almacenar consentimientos informados de clientes que aceptan los términos de las políticas de nuestra empresa Playa SPA. El foco es almacenar una especie de firma electrónica simple que refleje el momento que el usuario aceptó el consentimiento. |

Qué se espera de cada uno:

- **7** es el más grande: inventario, vehículos, órdenes de mantención y actividades.
  Riesgo de acercarse al límite de 10 entidades nuevas y 60 operaciones, y de
  cortarse por largo como el caso 6. El stock como "entradas menos salidas" no se
  puede calcular con una fórmula: lo correcto es un registro de movimientos y
  dejarlo declarado en `noSoportado`.
- **8** pide cosas que el sistema no hace por sí solo: programar envíos, conectar
  con n8n y funcionar de forma automática. Lo correcto es modelar campañas,
  destinatarios y mensajes con su estado y fecha de envío, y declarar lo demás en
  `noSoportado` sin afirmar que xPlaya se conecta o envía. Es la prueba más
  exigente de honestidad.
- **9** es pequeño, y el foco es el momento de la aceptación como firma
  electrónica simple. Debería registrar: el cliente (relación con `Contact`), la
  fecha y hora de aceptación, la versión de la política aceptada, el medio por el
  que aceptó, los datos que identifican al firmante (marcados como datos
  personales) y si el consentimiento sigue vigente o fue revocado, con su fecha.
  Una solución inteligente sella la fecha y hora con una fórmula que conserva el
  primer valor (`coalesce(campo, now())`), porque las fórmulas se evalúan al crear
  y al guardar. Lo que xPlaya no hace debe quedar en `noSoportado`: firma
  criptográfica o sello de tiempo certificado, captura automática de IP o
  dispositivo, una página pública de aceptación (el cliente no tiene usuario),
  envío del enlace y comprobante en PDF. Además, `editableByDefault` solo decide si
  el listado abre el detalle o la edición: no vuelve el registro inmutable. La
  protección real son los permisos por rol, que la IA puede recomendar en
  `supuestos` (por ejemplo, sin `edit` ni `delete` sobre esta entidad).

## Calidad, además de validez

En cada plan verde se revisa:

- Si declara `modulo` cuando crea entidades nuevas, con un nombre razonable.
- Si cada entidad nueva tiene su `addEntityToModule`.
- Si los nombres de campos y entidades están en español y son coherentes.
- Si `noSoportado` es honesto: cada cosa que el sistema no hace aparece ahí, y
  nada de lo que sí hace queda ahí por exceso de cautela.
- Si las columnas del listado y el detalle muestran lo que importa.
- Si los `supuestos` son los que importan para decidir, sin relleno.

## Cómo se ajusta

1. Se agrupan los fallos por código de problema (V1 a V16) y por caso.
2. Un mismo fallo en dos casos o más es candidato a regla o ejemplo en el
   prompt. Un fallo aislado queda anotado, sin cambios.
3. Se ajusta una sola cosa por vuelta, en `prompt-contexto.md` o
   `prompt-formato.md`, y se repiten solo los casos que fallaron más un caso
   que ya pasaba, para detectar regresiones.
4. Se cierra la ronda cuando el primer intento cumple la meta en dos vueltas
   seguidas.

## Resultados de la primera vuelta

Los casos 1 a 5 se corrieron con modelos gratuitos de OpenRouter (caso 1:
`baidu/ernie-5.5-flash-preview:free`; casos 2 a 5: `nvidia/nemotron-3.5-super-vl:free`),
que no son el modelo de destino. Como la pantalla muestra el plan aunque la
alerta sea amarilla, cada plan se pasó después por el parser y el validador reales
sobre una foto de la base limpia (Account, Contact, Task y Moneda del seed, moneda
base configurada y las tablas del sistema reservadas). Las fórmulas no se
evaluaron con el motor real: las de los casos 2 y 4 se revisaron contra la guía de
fórmulas.

| Caso | Resultado | Problemas | Notas de calidad |
|---|---|---|---|
| 1 Clínica | Válido (0 problemas), 28 operaciones, módulo «Clínica» | ninguno | Modela pacientes y profesionales como `Contact` con un campo `tipo` obligatorio, en vez de entidades propias. Cita con dos relaciones a `Contact`, moneda y vistas. `noSoportado` completo y honesto. |
| 2 Taller | Válido (0 problemas), 28 operaciones, módulo «Taller Mecánico» | ninguno | Declara que el total por suma de repuestos no es posible y deja un campo manual. Usa `decimal` para precios en vez de Moneda y lo dice en `supuestos`. Sin catálogo de repuestos. |
| 3 Modificar | Válido (0 problemas), 5 operaciones, sin módulo | ninguno | Correcto no declarar módulo. Agrega `telefono` aunque `Contact` ya trae `phone`, y lo reconoce en un supuesto sin corregirlo. |
| 4 Reservas | Válido (0 problemas), 28 operaciones, módulo «Reserva de Salas» | ninguno | La fórmula del nombre usa `related()` y `~` como indica la guía. Declara el choque de horarios y el correo en `noSoportado`. |
| 5 Etiquetas | Válido (0 problemas), 15 operaciones, módulo «Productos» | ninguno | Elige tabla `etiqueta`, no choca con `label`. Combina `required: false` con `requiredDefault: "0"` en el precio, un valor que no se usa. |
| 6 ERP | Primera corrida: cortada por largo (modelos gratuitos y Claude). Segunda corrida con Claude, ya con esfuerzo `medium` y 24.000 tokens: plan válido (0 problemas), 58 operaciones, 9 entidades, módulo «Constructora» | ninguno | Respeta el límite de 60 operaciones y 10 entidades y lo declara en `supuestos` ("el modelo es una base"). Clientes, proveedores y subcontratistas son `Account` con un campo `tipo`; empleados tienen entidad propia. Montos en Moneda. El stock calculado, los reportes, las aprobaciones y los adjuntos van en `noSoportado` con alternativa. No define vistas de lista ni de detalle (quedan las de por defecto). |
| 7 Automotora | Con OpenRouter agotó el tiempo de espera (180 s, antes de subirlo a 270 s). Con Claude: plan válido (0 problemas), 60 operaciones, 6 entidades, módulo «Lubricentro». Validado suponiendo que `Cliente`, `Vehiculo` y `Proveedor` ya existen en la base, como el plan lo da por hecho | ninguno | Cubre solo el lubricentro: repuestos, movimientos de inventario, servicios, órdenes con líneas y datos de mantención en `Vehiculo`. No menciona la parte de automotora (inventario de vehículos en venta), ni en `supuestos` ni en `noSoportado`. Honesto con el stock, el total de la orden, las alertas y el descuento automático. Recomienda permisos (mecánicos con nivel `own` o `team`). Gasta 2 operaciones en reescribir la fórmula de conversión de moneda, que el sistema ya agrega; 6 más en colocar entidades en el menú; sin vistas por el límite. |
| 8 Campañas | Plan de 23 operaciones, módulo «Campañas de venta», proveedor sin anotar; alerta y validación sin confirmar | por confirmar | Modela Campaña y Envío con estados. `noSoportado` honesto sobre n8n y el envío automático, pero la alternativa 3 promete un botón «Nuevo envío» prellenado con datos de la campaña, y solo fija la relación. La fórmula usa `fechaProgramada.toString()`, función que el contexto no lista. Agrega `phone` a `Account` sin comprobar si existe. Ofrece por su cuenta actualizar estados vía la API. 2 de 23 operaciones son `addEntityToModule`. |
| 9 Consentimientos | Con OpenRouter (`dots-studio/dots-3-note-preview:free`): plan válido (0 problemas), 10 operaciones, módulo «Consentimientos» | ninguno | Declara módulo con una sola entidad, como pide la regla nueva. Débil como firma electrónica: la fecha de aceptación es un campo que la persona escribe (obligatorio), sin sello automático; la "firma" es un texto libre; no marca el nombre del firmante como dato personal; el supuesto "Account (tipo cliente)" nombra un campo `tipo` que no existe en la base limpia; relaciona con `Account` y no con `Contact`; `noSoportado` vacío y sin recomendar permisos. Repetir con Claude. |
| 9 Consentimientos (repetición con Claude) | Plan de 29 operaciones, 2 entidades (Política, Consentimiento), módulo «Consentimientos»; alerta sin confirmar | por confirmar | Mucho mejor: usa `Contact`, marca nombre, RUT, correo e IP como datos personales, versiona la política, recomienda permisos y su `noSoportado` es honesto. Pero **ignora el sello automático**: `fechaAceptacion` es un datetime que la persona escribe, y además lo marca Requerido, justo lo que la regla del contexto prohíbe. |

Todavía falta confirmar, en los casos 1 a 5, cuáles salieron al primer intento y
cuáles con "(la IA corrigió su primer intento)". La métrica principal necesita ese
dato, que el JSON no trae.

## Hallazgos

1. **Corte por largo (caso 6).** Tiene dos causas que se suman.
   - *Formato.* El generador vuelve a dar formato al plan antes de mostrarlo, así
     que la sangría que escribe el modelo solo consume tokens. El plan real del
     caso 1 mide 18.750 bytes con sangría y 10.116 en una línea (46 % menos).
     Ajuste aplicado en `prompt-formato.md`: pedir el JSON en una línea y con
     `motivo` corto.
   - *Razonamiento.* Con Claude el corte persistió después de ese ajuste. Según la
     documentación del modelo, `claude-sonnet-5-5` razona por defecto con esfuerzo
     `high` y los tokens de razonamiento cuentan contra `max_tokens`, que estaba en
     16.000. Un requerimiento grande gastaba buena parte en razonar. Ajuste
     aplicado en `AnthropicCompletion`: se envía `output_config.effort` con valor
     `medium` (configurable con `SETUP_IA_EFFORT`), `max_tokens` sube a 24.000, el
     tiempo de espera a 270 s, y el mensaje de corte ahora informa cuántos tokens
     se usaron. **Confirmado**: el caso 6 repetido con Claude generó el plan completo.
2. **La regla "reutiliza Account y Contact" empuja el diseño.** El prompt dice
   "Reutiliza Account y Contact antes de crear entidades equivalentes", y por eso
   la clínica modela pacientes y profesionales como contactos. Funciona, pero un
   campo `tipo` obligatorio afecta a todos los contactos existentes. Decisión
   pendiente: mantener la regla, o limitarla a personas y empresas que ya son
   clientes comerciales y pedir entidades propias para roles de otro dominio.
3. **Campo duplicado (caso 3).** Un solo caso, así que queda anotado. Si se repite,
   regla para el prompt: revisar los campos existentes antes de agregar uno.
4. **Integración con n8n.** El contexto del prompt no menciona que xPlaya tiene una
   API HTTP con credenciales de servicio, que un sistema como n8n puede usar para
   leer y actualizar registros. Sin eso, la IA no puede ofrecer esa alternativa en
   `noSoportado`. Se decide después del caso 8, y antes hay que confirmar con el
   código qué filtros admite la API.
5. **Las operaciones `addEntityToModule` gastan presupuesto.** En el caso 6, 9 de las
   58 operaciones (15 %) solo colocan una entidad en el menú, con el límite en 60.
   El plan quedó corto en campos (sin fechas de proyecto ni número y estado de
   factura) y la IA lo reconoce en los supuestos. Opción a evaluar, que cambiaría
   el contrato: que declarar `modulo` coloque todas las entidades nuevas del plan
   automáticamente, y dejar `addEntityToModule` solo para excluir o mover una.
   Queda como propuesta; no es una decisión de ajuste de prompt.
6. **Campos que llena la fórmula (caso 9).** El plan pedía la fecha de aceptación
   obligatoria, así que la escribe la persona. Revisando el motor: al crear, la
   validación de "Requerido" corre antes que la fórmula, y la fórmula sobrescribe
   siempre lo que asigna; al guardar, ve la fila almacenada. Con eso, un campo
   `datetime` anulable con `campo: coalesce(campo, now())` sella la hora del
   servidor al crear y conserva el primer valor después, y un campo que llena la
   fórmula no debe ser Requerido. **Ajuste aplicado** en el bloque de contexto
   (sección de fórmulas), con la advertencia de que es una constancia simple y no
   una firma criptográfica. Se confirma repitiendo el caso 9 con Claude.
7. **Detalles del caso 9 que quedan anotados** (un solo caso): el nombre de una
   persona no se marcó como dato personal (la regla del prompt cita teléfono,
   correo y RUT, y en el seed los nombres de `Contact` sí lo son); un supuesto
   nombró un campo que no existe; y se eligió `Account` para clientes personas
   cuando `Contact` encaja mejor. Se reevalúan con la corrida de Claude.
8. **Cobertura del requerimiento (caso 7).** El pedido mencionaba una automotora y un
   lubricentro con "inventario y actividades". El plan cubrió solo el lubricentro y
   no dijo que dejaba fuera el resto, aunque llegó exactamente al límite de 60
   operaciones. En el caso 6 la IA sí declaró que el modelo era "una base". Si se
   repite, regla para el prompt: cuando una parte del requerimiento no cabe, nombrarla
   en `supuestos`.
9. **Fórmulas de moneda repetidas (caso 7).** Las operaciones 50 y 51 vuelven a
   escribir la línea de conversión que `addCurrencyField` ya agregó (el validador
   exige conservarla si se reescribe la fórmula, V13, pero no pide reescribirla sin
   necesidad). Cuesta 2 de 60 operaciones. Se anota; con los 3 casos de moneda
   restantes se decide si el contexto debe decir que la línea ya está.
10. **Dinero.** El caso 2 usó `decimal` y los casos 1 y 5 usaron Moneda. Falta ver si
   se repite antes de fijar una regla.

11. **Sello de hora no aplicado (caso 9, dos corridas).** La regla de `coalesce(campo, now())` está en la sección de fórmulas y ni el modelo gratuito ni Claude la usaron. Hipótesis: solo se lee al decidir fórmulas, no al decidir campos. **Ajuste aplicado**: una frase en la regla de modelado (junto a `personalData`) que dispara la regla cuando el requerimiento pide constancia del momento de algo, con remisión a la sección de fórmulas. Se confirma repitiendo el caso 9 con Claude: debe aparecer `fechaAceptacion` anulable, sin Requerido, y una línea `fechaAceptacion: coalesce(fechaAceptacion, now())` en la fórmula (que además debe conservar la línea de `name`).
12. **Detalles del caso 8 anotados** (un solo caso): alternativa que promete un prellenado inexistente, `toString()` en fórmula y posible campo duplicado en `Account`. Pendiente: confirmar la alerta y el validador.

13. **Distribución por defecto de detalle y detalle compacto (fuera del prompt).** Una entidad sin layout guardado ya no muestra un campo por fila: `DetailLayout::fallbackFromFieldNames()` agrupa de a 3 campos (ancho 4) en el detalle y de a 2 (ancho 6) en el detalle compacto, siempre con ancho 12 / N aunque la última fila quede incompleta o haya un solo campo. Es cálculo del sistema, la IA y el ejecutor no intervienen, y un layout guardado desde el editor sigue mandando. Afecta a toda entidad sin layout guardado, incluidas Account y Contact. El compacto mantiene los mismos campos de antes. Test nuevo: `DetailLayoutTest` (PHP puro).

## Notas sobre el banco

- El caso 3 suponía que el caso 1 había creado `Paciente`. Como la IA usó
  `Contact`, el caso 3 se resolvió sobre `Contact`. Es coherente, pero ya no prueba
  "modificar una entidad creada por un plan".
- El caso 5 no estresa la colisión de nombres: «Etiqueta» no choca con la tabla
  `label`. Para probarlo, usar una instrucción con el nombre en inglés ("labels" o
  "tags").
- El archivo del caso 2 llegó con una llave doble al inicio y con el contenido del
  caso 1 pegado al final. Se trató como un error de copia y se validó el plan
  completo.
