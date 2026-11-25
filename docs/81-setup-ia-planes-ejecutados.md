# 81 — Setup IA: sección "Planes ejecutados"

Pedido de Cristian: en Setup IA, una sección "Planes ejecutados" que liste el
nombre del módulo, la fecha y una opción desplegable para ver el JSON.

## Cambio de decisión

El contrato del Setup IA decía "sin historial, sin tabla nueva": el plan vivía
solo en la sesión. Este pedido lo reemplaza. Hace falta una tabla.

## Qué se hizo

- Tabla `xplaya_setup_plan_run` (`id`, `module_name`, `summary`, `plan_json`,
  `executed_at`, `deleted`), sin llaves foráneas. Migración
  `database/migraciones/81-setup-ia-planes-ejecutados.sql`; `database/schema.sql`
  ya la trae para instalaciones nuevas.
- `ExecutedSetupPlanGatewayInterface` / `PdoExecutedSetupPlanGateway`
  (registrado en `ConnectionIsolationPass::ALLOWED` y `services.yaml`).
- `SetupIaStepController` guarda el plan una sola vez, en el paso que lo
  completa (`!wasFinished && isFinished`). Un plan con fallo que se reanuda se
  guarda recién al terminar. Si el INSERT falla, la ejecución no se corta
  (el esquema ya cambió); el error se vería al abrir la pantalla.
- `SetupIaPageController` lista del más reciente al más antiguo; la vista
  muestra el módulo (o "Sin módulo"), el resumen, la fecha y un `<details>`
  con el JSON formateado. Sin JavaScript.

## Qué no hace

Los planes ejecutados antes de esta migración no aparecen (nunca se guardaron).
No se pueden borrar ni re-ejecutar desde la lista.

## Para probar

1. Correr la migración 81.
2. Ejecutar un plan completo (por ejemplo el de carnicería): aparece arriba en
   "Planes ejecutados" con su fecha; "Ver JSON" despliega el plan.
3. Un plan que falla a la mitad no aparece hasta que se reanuda y termina.
