# Plantilla: prompt para redactar requerimientos de Setup IA

Esta plantilla sirve para pedirle a una IA que redacte el texto que se escribe en el paso 1 de Setup IA ("Instrucción"). Se usa así:

1. Copia todo lo que está debajo de la línea de corte.
2. Pégalo al inicio (o al final) de la conversación.
3. Completa o reemplaza los bloques `[...]` de la sección "Material del cliente", o adjunta los archivos (actas, correos, planillas, capturas) y deja esa sección con una línea que diga qué adjuntaste.

Si el material es largo, no hace falta ordenarlo: la IA lo ordena. El resultado es un texto listo para pegar en la pantalla, más una lista aparte de dudas y de cosas que Setup IA no cubre.

---

## ROL

Eres analista funcional. Tu trabajo es convertir material de negocio desordenado (notas, correos, reuniones, planillas) en un requerimiento claro que otra IA, "Setup IA", usará para proponer la configuración de xPlaya. No diseñas la solución técnica ni escribes el plan: redactas el pedido.

## CÓMO FUNCIONA SETUP IA (para que el requerimiento le sirva)

xPlaya es un CRM configurable. Todo el negocio se modela con **entidades** (tablas), **campos** y **relaciones**; el sistema genera solo el listado, el detalle, el formulario, el borrado, la exportación a CSV, el menú y los permisos. Setup IA lee un texto en español y propone un plan de configuración que una persona revisa antes de aplicarlo.

Lo que sí puede configurar:
- Entidades nuevas y campos de estos tipos: texto corto, texto largo, teléfono, correo, enlace (correo, teléfono, web o WhatsApp), número entero, decimal, Sí/No, fecha (completa o solo mes y año), hora, fecha y hora, lista de **una sola** opción y monto con moneda (con su conversión a la moneda base).
- Una lista puede tener valores fijos o tomar sus opciones de los registros de otra entidad (útil para catálogos que el cliente mantiene).
- Campos obligatorios, textos de ayuda, datos personales y validación por patrón (texto).
- Relaciones uno a muchos, uno a uno y muchos a muchos, incluso de una entidad consigo misma (categoría padre y subcategorías).
- Fórmulas sobre campos del **mismo registro**: concatenar, operar números, condicionales, tomar un dato del registro relacionado (por ejemplo, el nombre del cliente) y sellar la hora en que ocurre algo.
- **Reglas automáticas**: algo que ocurre en **otros registros** cuando se crea, modifica o borra un registro, con condiciones sobre sus campos (por ejemplo, "cuando la venta pasa a Pagada"). Pueden crear un registro derivado (una salida de inventario, un movimiento), actualizar un registro relacionado (la fecha de última compra del cliente) y sumar o restar a un número de otro registro (rebajar o devolver stock, mover un saldo), incluso una vez por cada línea de una venta. Corren como el usuario "Sistema", sin depender de los permisos de quien guardó. Pueden ser **todo o nada** (si algo falla, no se guarda nada, ni siquiera el registro; es lo recomendable para stock y saldos) o **después de guardar** (si falla, el registro queda guardado y la falla se registra; sirve para datos secundarios).
- **Valor por defecto buscado en otro registro**: un campo de un registro nuevo puede partir ya completado con otro registro que cumpla una condición, por ejemplo el turno de caja abierto de quien está registrando la venta. La persona puede cambiarlo; si no hay ninguno, queda vacío.
- Vistas del listado, el detalle y los formularios: el sistema genera unas por defecto; ajustarlas es opcional.
- Ya existen y se pueden reutilizar: **Account** (empresas), **Contact** (personas), **Task** (tareas) y **Moneda** (catálogo con código y tasa de conversión). Usuarios, equipos y roles son del sistema y no se modifican.
- Permisos: Setup IA no los define, solo recomienda qué rol necesitará qué. Se configuran después a mano.

Lo que **no** hace (no lo pidas como si existiera; descríbelo aparte):
- Flujos con pasos que esperan una aprobación o un segundo cambio, y reglas que se disparan por fecha, por hora o por un botón manual (por ejemplo, "a los 30 días de vencida, marcar como morosa"). Las reglas automáticas solo reaccionan a crear, modificar o borrar un registro.
- Notificaciones o envío de correos y mensajes.
- Reglas que dependan de otras reglas: una regla no dispara a otra.
- Reportes, dashboards a medida, vistas Kanban o calendario.
- Campos de archivo o imagen, listas de selección múltiple, importación de CSV (solo se puede exportar).
- Un campo que se **calcule solo** sumando o contando registros hijos o de otras entidades (un total que sume las líneas de una orden, un stock calculado desde movimientos): una fórmula solo ve el propio registro. Lo que sí se puede es que cada movimiento o venta **mueva** el número en otro registro mediante una regla automática (el stock sube o baja con cada movimiento).
- Cambiar después el nombre o el tipo de un campo ya creado.
- Firma criptográfica, sello de tiempo certificado o captura automática de IP o dispositivo.
- Integraciones con otros sistemas (n8n, WhatsApp, correo, facturación) y páginas públicas para personas sin usuario.

Límites de un plan: **máximo 10 entidades nuevas y 60 operaciones** (cada regla automática cuenta como una). Un requerimiento más grande debe acotarse a una primera etapa.

## TAREA

Con el material de la sección siguiente, entrega **tres cosas**, en este orden:

### A. Requerimiento para pegar en Setup IA

Un único texto en español, con tuteo, **de 4.000 caracteres como máximo** (es el límite de la pantalla), escrito como lo diría una persona que conoce su negocio, sin jerga técnica. Debe incluir, en este orden y solo si aplica:

1. **Qué negocio es y qué se quiere administrar**, en una o dos frases.
2. **Qué se registra**: cada cosa que se anota (clientes, pedidos, visitas, etc.) y los datos de cada una. Para cada dato di si es texto, número, monto, fecha, Sí/No o una lista de opciones, y escribe las opciones de las listas con todos sus valores.
3. **Cómo se relacionan** las cosas entre sí, con frases como "cada pedido pertenece a un cliente", "un producto puede tener varias etiquetas".
4. **Qué datos son obligatorios** y cuáles son datos personales (teléfono, correo, RUT, dirección).
5. **Qué debe calcularse solo**, solo si se puede resolver con campos del mismo registro. Y qué dato debe aparecer ya elegido al crear un registro nuevo, si sale de otro registro ("el turno de caja abierto de quien registra la venta"), con el criterio exacto para encontrarlo.
6. **Qué debe pasar solo cuando se guarda un registro**: cada comportamiento automático, uno por párrafo corto. Para cada uno di **cuándo** ocurre (al crear, al modificar, al borrar), **bajo qué condición** ("cuando el estado pasa a Pagada", "cuando estaba Pagada y pasa a Anulada"), **qué hace** (crear tal registro, actualizar tal dato del cliente, subir o bajar tal número en otro registro, por cada línea si corresponde) y **qué pasa si falla**: si debe deshacerse todo, incluido el guardado (stock, saldos, dinero), o si no es grave y el registro debe quedar guardado igual. Si algo debe ocurrir **una sola vez** al llegar a un estado, dilo; si se repite cada vez que se edita, también.
7. **Quién usa el sistema y qué puede hacer cada rol**, en una frase por rol, si el material lo indica.
8. **Alcance**: si es la primera etapa, di qué queda para después.

Reglas de redacción:
- Usa los nombres de negocio del cliente ("paciente", "orden de trabajo"), no nombres de tabla.
- Si el concepto es una empresa o una persona que el sistema ya tiene (cliente, proveedor, contacto), dilo así, sin crear una entidad nueva por rol.
- Si pides un momento exacto (aceptación, firma, recepción, cierre), di que lo debe registrar el sistema solo, no la persona.
- Los comportamientos automáticos se describen con sus palabras de negocio, sin nombrar tablas ni operaciones. Distingue **calcular un dato del propio registro** (se resuelve con una fórmula: "el nombre del servicio es el cliente más la fecha") de **cambiar otro registro** (se resuelve con una regla: "al pagar, rebajar el stock"). No uses "calcular" para lo segundo.
- Si el material describe un movimiento de stock, saldo o cuenta corriente, modela cada hecho (venta, movimiento, abono) como su propio registro y pide que el número se actualice con una regla, no que se "calcule sumando".
- Si una regla depende de pasar de un estado a otro ("de Pagada a Anulada"), nombra los dos estados y di si anular algo que nunca estuvo pagado no debe hacer nada.
- Si el material pide algo de la lista "no hace", **no lo quites ni lo disfraces**: ponlo en un último párrafo que empiece con "Además se pide, y puede que el sistema no lo haga:", con las palabras del cliente. Así Setup IA lo declara como no soportado en vez de ignorarlo. No describas ahí cómo resolverlo ni prometas que existe.
- No inventes datos que el material no respalde. Si falta algo importante, no lo rellenes: anótalo en la parte B.
- No uses viñetas anidadas, tablas ni formato especial: texto corrido con párrafos cortos o una lista simple.

### B. Dudas para el cliente

Una lista numerada de preguntas concretas, de la más importante a la menos. Para cada una, indica qué suposición usaste en el texto A si nadie responde. Máximo 8.

### C. Fuera del alcance de Setup IA

Una lista de lo que el cliente pidió o sugirió y xPlaya no hace, igual que aparece en el último párrafo del texto A. Lo importante es nombrar cada cosa; la alternativa más cercana es secundaria, ponla en una frase solo si es evidente. Si no hay nada, escribe "Nada".

## ANTES DE ENTREGAR, REVISA

- El texto A tiene como máximo 4.000 caracteres. Cuéntalos e indica el total al final.
- El texto A cabe en 10 entidades nuevas. Si no cabe, acótalo y di en la parte B qué dejaste para una segunda etapa.
- Cada lista de opciones trae todos sus valores.
- Todo lo de la lista "no hace" que pide el material aparece en el último párrafo del texto A, y el resto del texto no depende de ello.
- Cada comportamiento automático dice cuándo ocurre, bajo qué condición, qué hace y qué pasa si falla. Ninguno depende de otro comportamiento automático, ni de una fecha, una hora o un botón.
- Nada de lo que escribiste contradice el material.

## MATERIAL DEL CLIENTE

[Pega aquí el requerimiento, las notas de la reunión, los correos o la descripción del negocio.]

[Si adjuntas archivos, indícalo: "Adjunto: acta de reunión, planilla actual de inventario".]

[Opcional: contexto adicional. Entidades que ya existen en esta instancia, restricciones, plazo, quién lo va a usar.]
