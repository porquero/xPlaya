# 76 — Setup IA, ronda 1 (B049): foto del esquema y validador del plan

Primera ronda del plan de `docs/setup-ia-plan-de-implementacion.md`. Es solo
lectura: no crea entidades, no llama a la IA, no tiene pantalla. Deja listo
lo que las rondas siguientes necesitan para no ejecutar nada a ciegas.

## Qué quedó

Todo en `packages/xplaya-core/src/Admin/SetupIa/` (namespace
`Xplaya\Core\Admin\SetupIa`):

| Clase | Para qué sirve |
|---|---|
| `SchemaSnapshotBuilder` | Arma la "foto" del esquema desde `EntityMetaProviderInterface`. Ese catálogo solo conoce entidades de xPlaya (de código o creadas desde el Entity Manager), así que ninguna tabla ajena puede aparecer. Se genera en cada solicitud: no hay archivo que mantener al día. Solo salen campos `Standard`. |
| `SchemaSnapshot` | La foto como valor inmutable (`toArray()` / `toJson()`, lo que se le entrega a la IA). |
| `SetupPlanParser` | V1–V4: JSON válido, forma del plan, operación dentro del catálogo, argumentos completos y bien tipados, ids únicos. Con cualquier error no devuelve plan. |
| `OperationCatalog` | Las 15 operaciones permitidas y el tipo de cada argumento. Todo lo que no esté acá se rechaza. |
| `SetupPlanValidator` | V5–V15 sobre un esquema simulado (`SimulatedSchema`): cada operación se valida contra lo que las anteriores crearían. Nunca toca la base. |
| `PlanIssue`, `PlanOperation`, `SetupPlan`, `PlanParseResult` | Valores de apoyo. |

Registro en `Resources/config/services.yaml` (junto a los demás servicios de
Admin). Deptrac: la capa Admin ya puede importar Access y Schema, que es todo
lo que estas clases usan.

## Decisiones que conviene conocer

- **Un error no se propaga en cascada.** Si `createEntity` falla, las
  operaciones que dependen de esa entidad no repiten "no existe": la causa
  raíz ya está reportada una vez.
- **Error de orden con pista.** Si una operación usa una entidad que un
  `createEntity` posterior sí crea, el mensaje nombra esa operación y pide
  moverla antes (es el fallo más común de un plan generado). Igual con
  `enableCustomization`.
- **`setEntityFormula` no puede borrar líneas existentes.** `addCurrencyField`
  agrega una línea `…Convertido` a la fórmula de la entidad; un
  `setEntityFormula` posterior reemplaza el script entero. El validador
  rechaza (V13) un script que omita una línea ya presente en la fórmula
  simulada.
- **`related()` se revisa dos veces.** Estáticamente (solo relaciones
  `belongsTo`/`linkParent` o campos `enum` con entidad fuente) y luego con
  `FormulaEvaluatorInterface::validate()` sobre un `EntityMeta` armado desde
  el estado simulado.
- **Valores por defecto como texto.** `default` y `requiredDefault` van como
  string en el plan (el catálogo los tipa así). La IA debe mandar `"0"`, no
  `0`; si manda un número, el parser lo rechaza con V3.
- **`nullable` omitido = true**, igual que el formulario de campos.
- Un campo `enum` nunca se crea NOT NULL ni con default; `text` tampoco
  (mismas reglas que `SchemaSynchronizer::addField()`).

## Límites conocidos

- La foto solo incluye campos `Standard`: una vista que pida un campo de
  auditoría (`createdAt`…) se rechaza con V14 aunque `SchemaSynchronizer` la
  aceptaría. Es intencional para la primera versión: la IA no los ve.
- Las columnas físicas reservadas (`id`, `created_at`, `modified_at`,
  `created_by_id`, `modified_by_id`, `deleted`, `assigned_user_id`) están
  escritas a mano en el validador. Si el motor suma una columna de sistema
  nueva, hay que agregarla ahí.
- `SchemaSnapshotBuilder` no tiene prueba unitaria propia (depende de
  `SchemaGatewayInterface`, demasiado grande para un doble a mano); se
  cubre cuando exista la pantalla de la ronda 3.

## Qué falta para probarlo

1. Desde `backend`: `php bin/phpunit --testsuite unit` (tests nuevos en
   `backend/tests/Unit/Admin/SetupIa/`: parser y validador, 34 casos).
2. `backend\vendor\bin\deptrac analyse --config-file=deptrac.yaml` (desde la raíz).
3. Con la app levantada, `bin/console debug:container 'Xplaya\Core\Admin\SetupIa\SchemaSnapshotBuilder'`
   debe resolver sin errores de autowiring.
4. Verificación contra el evaluador real: el validador se probó aquí con un
   doble de `FormulaEvaluatorInterface`; falta confirmar que
   `SymfonyFormulaEvaluator::validate()` acepta el `EntityMeta` sintético
   (campos + relaciones + layout vacío) en un caso real, p. ej. la fórmula de
   Cotización.
