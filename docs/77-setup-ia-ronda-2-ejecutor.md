# 77 — Setup IA, ronda 2 (B050): ejecutor del plan

Segunda ronda de `docs/setup-ia-plan-de-implementacion.md`. Sigue sin
pantalla ni IA: es la pieza que, dado un plan, lo aplica de verdad. La
pantalla de la ronda 3 solo tendrá que llamarla una vez por solicitud.

## Qué quedó

En `packages/xplaya-core/src/Admin/SetupIa/`:

| Clase | Para qué sirve |
|---|---|
| `SetupPlanExecutor` | `step(PlanRun): PlanRun` intenta **una** operación (la siguiente pendiente, o reintenta la fallida) y devuelve el avance actualizado. Traduce cada operación del catálogo al método público de `SchemaSynchronizer`; no escribe SQL ni toca gateways. |
| `PlanRun` | El avance: el plan más el resultado de cada operación. Inmutable y serializable (`toArray`/`fromArray`) para guardarlo en la sesión entre solicitudes. |
| `OperationResult` | `hecha` o `fallida` con su mensaje; sin resultado, la operación está `pendiente`. |

También `SetupPlan::toArray()` y `PlanOperation::toArray()`, que escriben el
plan en la misma forma que lee `SetupPlanParser`.

## Cómo se comporta

- **Revalida antes de cada operación**, contra el esquema real de ese momento
  (que ya incluye lo aplicado). Solo bloquean los errores de la operación que
  va a ejecutarse; los de operaciones posteriores se ven cuando les toque. Un
  plan validado hace rato, o editado tras un fallo, no se ejecuta a ciegas.
- **Se detiene en la primera que falla.** Las anteriores quedan aplicadas
  (los cambios de esquema no se deshacen) y las siguientes quedan pendientes.
  El mensaje de la fallida es el de la validación (`[V7] …`) o el que lanzó
  `SchemaSynchronizer`.
- **Reanudar** = volver a llamar `step()`. Si el usuario corrigió el plan, se usa
  `PlanRun::withEditedPlan($planEditado)`: las operaciones hechas deben seguir
  idénticas y en el mismo orden (reordenar las claves del JSON no cuenta como
  cambio); si no, lanza `InvalidArgumentException` con el id de la operación
  tocada. El resultado de la fallida se descarta para reintentarla.
- **Operación que falla a medias.** Las operaciones de un paso (crear campo,
  relación…) son un solo DDL; `addCurrencyField` y `createEntity` provisionan
  varias cosas seguidas y la base no es transaccional. Si fallan a la mitad,
  la revalidación del reintento verá lo que quedó (choque V7) y pedirá editar
  la operación; no se intenta deshacer nada automáticamente.
- Sin historial y sin tabla nueva: el estado vive donde lo guarde quien llama
  (sesión en la ronda 3). Si se cierra la sesión, el plan se pierde.

## Servicios

`SetupPlanExecutor` registrado en `Resources/config/services.yaml`; alias
públicos de prueba `test.xplaya.setup_plan_executor` y
`test.xplaya.setup_snapshot_builder` en `backend/config/packages/test/services.yaml`.

## Cómo se prueba

- Unitario (`backend/tests/Unit/Admin/SetupIa/PlanRunTest.php`, 7 casos): avance,
  fallo y reintento, edición que respeta lo hecho, ida y vuelta por arreglo.
- Integración (`backend/tests/Integration/SetupPlanExecutorTest.php`, 5 casos,
  necesita MariaDB): el plan de carnicería de punta a punta (12 operaciones),
  uno que falla a la mitad y queda detenido con lo anterior aplicado,
  reanudación tras editar, revalidación contra el esquema real, y plan
  terminado que no se vuelve a ejecutar.

## Verificación

- `vendor\bin\phpunit tests\Unit\Admin\SetupIa`: 41/41.
- `vendor\bin\phpunit tests\Integration\SetupPlanExecutorTest.php`: 5/5 contra MariaDB
  (el plan de carnicería de 12 operaciones corre de punta a punta, incluido el
  evaluador de fórmulas real). Requiere la base `xplaya_test` con permisos para
  el usuario `xplaya` (docs/06).
- Al correrlo apareció un duplicado previo en `database/seed_demo.sql` (la vista
  lista de `Moneda` ya la siembra `schema.sql`); se quitó del seed.
- `backend\vendor\bin\deptrac analyse --config-file=deptrac.yaml` (desde la raíz): 0 violaciones.
