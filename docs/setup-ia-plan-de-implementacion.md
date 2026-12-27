# Setup IA: plan de implementación por rondas

> **Documento histórico.** Las rondas 1 a 5 ya se implementaron. Para saber qué hace hoy Setup IA, usa `setup-ia-contrato-del-plan.md` y `setup-ia-contexto-xplaya.md`.

Propuesta para construir Setup IA según `setup-ia-contexto-xplaya.md` y `setup-ia-contrato-del-plan.md`. Cada ronda se puede probar y commitear por separado, con el mismo ritmo de siempre (un `docs/NN`, una fila en `ESTADO.md`, filas en 🔧 hasta que se pruebe de verdad).

## Orden y por qué

La IA es la pieza más incierta y la más fácil de reemplazar, así que va al final. Las primeras rondas son deterministas y se prueban con planes escritos a mano. Desde la ronda 3 ya se puede recorrer la pantalla completa pegando un plan, sin clave de IA. Eso deja la parte arriesgada (la IA) aislada detrás de una interfaz.

## Ronda 1 (B049): foto del esquema y validador del plan

**Qué se construye**

- Modelo del plan: clases `SetupPlan` y `PlanOperation` que leen el JSON del contrato.
- `SchemaSnapshotBuilder`: arma la foto del esquema desde `EntityMetaProviderInterface` (entidades, campos, valores de Lista, relaciones, fórmula, moneda base; sin campos internos).
- `SetupPlanValidator`: aplica las validaciones V1 a V15 contra un estado simulado (la foto más lo que crean las operaciones anteriores). Devuelve una lista de errores, cada uno con el `id` de la operación y un mensaje en español. Para las fórmulas reutiliza `FormulaEvaluatorInterface::validate()`.

**Dónde vive**: `Admin/` (PHP puro, sin símbolos de Symfony, regla 13). Los métodos de `SchemaSynchronizer` no se tocan.

**Cómo se prueba**: tests unitarios que no necesitan base de datos, uno por regla de validación (plan válido, y un plan roto por cada V). Son los más fáciles de correr con tu PHP de Windows. Un test de integración arma la foto contra MariaDB y comprueba que no incluye campos internos.

**Terminado cuando**: un plan válido de carnicería pasa sin errores y cada regla V tiene al menos un test que falla con el plan roto correspondiente.

## Ronda 2 (B050): ejecutor del plan

**Qué se construye**: `SetupPlanExecutor`, que traduce cada operación del contrato al método público de `SchemaSynchronizer` correspondiente y ejecuta **una operación por llamada**, devolviendo su resultado (`hecha` o `fallida` con el motivo). Antes de cada operación vuelve a validar contra el esquema real.

**Decisión de diseño**: una operación por solicitud HTTP, con el estado del plan (lista, posición, resultados) guardado en la sesión. Esto evita topes de tiempo de PHP en planes largos, da avance en vivo sin tabla nueva y permite reanudar desde la operación fallida. Encaja con la decisión de no tener historial: si se cierra la sesión, el plan se pierde.

**Cómo se prueba**: tests de integración contra MariaDB con el plan de carnicería completo (verifica que las entidades, campos y relaciones quedan creados), un plan que falla a la mitad (verifica que se detiene y que lo anterior sigue aplicado) y la reanudación.

**Terminado cuando**: el plan de carnicería se ejecuta de punta a punta y un plan con un fallo provocado queda detenido en esa operación.

## Ronda 3 (B051): pantalla de los cuatro pasos, con plan pegado a mano

**Qué se construye**: la sección "Setup IA" en la administración (`ROLE_ADMIN`, ítem de menú).

1. Instrucción: cuadro de texto. En esta ronda la IA todavía no responde, y se agrega un modo "Pegar plan" para desarrollo.
2. Plan: editor de JSON con botón "Validar" y la lista de errores por `id`.
3. Aceptar o modificar: el mismo editor, con revalidación al editar.
4. Ejecutar: botón que dispara las operaciones una por una desde JavaScript, con avance en vivo y opción de reanudar.

**Dónde vive**: controladores en `Http/Controller/` (uno por caso de uso), vistas en `Resources/views/admin/setup_ia/`, JS en `backend/assets/app.js`, etiquetas en i18n.

**Cómo se prueba**: tú, en el navegador, con planes de ejemplo (uno válido, uno con errores). Es la primera ronda que exige prueba manual de verdad.

**Terminado cuando**: pegas un plan, lo ves validado, lo editas, lo ejecutas y las entidades aparecen en el menú.

## Ronda 4 (B052): generador de plan con IA

**Qué se construye**

- Interfaz `PlanGeneratorInterface` en `Access/Contract/`.
- Implementación en `Infrastructure/Ai/`, que llama al proveedor con el cliente HTTP de Symfony (`symfony/http-client` ya está instalado). Clave leída de una variable de entorno, sin pantalla.
- El prompt se arma con tres partes: el bloque de contexto (archivo dentro del paquete), la foto del esquema y la instrucción del usuario.
- Si la respuesta no es JSON válido o no pasa el validador, se hace **un reintento** devolviéndole a la IA los errores; si sigue mal, se muestra el error al usuario.
- El paso 1 de la pantalla pasa a llamar al generador.

**Cómo se prueba**: un generador falso devuelve planes fijos, para probar el reintento y el manejo de errores sin gastar llamadas. La llamada real al proveedor la pruebas tú con tu clave, ya que yo no puedo ejecutarla desde aquí.

**Terminado cuando**: una instrucción real devuelve un plan que pasa el validador, o un error claro cuando no lo logra.

## Ronda 5 (B053): afinar con casos reales

Se corren de cinco a ocho requerimientos reales (carnicería, clínica, taller, etc.) y se mide cuántos planes pasan la validación a la primera. Se ajusta el bloque de contexto y los ejemplos según los fallos más frecuentes. No se agrega funcionalidad; es iteración sobre el texto del prompt.

## Reglas del proyecto que aplican en todas las rondas

- Regla 13: `Admin/` y `Access/` sin símbolos de Symfony; el cliente HTTP y el acceso a la sesión viven en `Infrastructure/` y `Http/`.
- Regla 14: ningún comentario ni texto de interfaz cita `docs/NN`.
- Regla 15: no hay cambios de esquema físico en ninguna ronda, así que no hay `.sql` de migración.
- `deptrac` y `phpunit` los corres tú; yo entrego `php -l` y revisión estática.

## Riesgos

- **Planes inválidos de la IA**: se mitiga con el validador y el reintento de la ronda 4. La ronda 5 existe para bajar la tasa de fallos.
- **Cambios de esquema irreversibles**: un plan aceptado por error crea tablas reales. Se mitiga con la pantalla de aceptación que avisa que nombres y tipos no se cambian después.
- **Estado en sesión**: si la sesión expira durante la ejecución, el plan se pierde y lo ya aplicado queda en el esquema. Se acepta en esta versión por la decisión de no guardar historial.
- **Costo y latencia de la IA**: una llamada con el bloque, la foto y la instrucción. Se mide en la ronda 4.
