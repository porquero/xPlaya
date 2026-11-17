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
| 7 | (por definir) |
| 8 | (por definir) |
| 9 | (por definir) |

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

## Resultados

| Caso | Proveedor / modelo | Resultado | Problemas (códigos) | Notas de calidad |
|---|---|---|---|---|
| 1 | | | | |
| 2 | | | | |
| 3 | | | | |
| 4 | | | | |
| 5 | | | | |
| 6 | | | | |
| 7 | | | | |
| 8 | | | | |
| 9 | | | | |
