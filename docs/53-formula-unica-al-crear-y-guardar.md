# 53 · Fórmulas: un solo script, corre al crear Y al guardar (B032)

## Pedido de Cristian (verbatim, en vivo)

> En la configuración de fórmulas en Entidad, elimina la opción "Al
> crear" y cambia la ejecución a para todo evento, es decir, al crear o
> guardar

## Qué había antes (docs/19)

La pantalla "Fórmulas" de una entidad (`/admin/schema/entities/{entity}/formula`)
tenía DOS textareas independientes:

- "Al crear" (`formulaOnCreate`) — corría solo dentro de `DataAccess::create()`.
- "Al actualizar" (`formulaOnUpdate`) — corría solo dentro de `DataAccess::update()`.

Cada uno se guardaba en su propia columna de `xplaya_entity_formula`
(`formula_on_create`/`formula_on_update`), y `DataAccess::applyComputedFields()`
elegía uno u otro script según el evento (`$onCreate` booleano). Si querías
que la misma regla corriera en los dos eventos, tenías que pegar el mismo
texto en las dos cajas — y mantenerlas sincronizadas a mano para siempre.

## Qué se hizo

Se sacó la distinción por evento de punta a punta, no solo de la UI:

- `xplaya_entity_formula` pasa a tener una sola columna, `formula`
  (antes `formula_on_create`/`formula_on_update`).
- `EntityFormulaGatewayInterface::findAll()` devuelve
  `array<string, ?string>` (antes un array con las dos claves);
  `setFormulas($entityName, $onCreate, $onUpdate)` pasa a ser
  `setFormula($entityName, $formula)`.
- `EntityMeta::$formulaOnCreate`/`$formulaOnUpdate` se funden en
  `EntityMeta::$formula` — un solo string opcional.
- `SchemaSynchronizer::setEntityFormulas()` pasa a ser
  `setEntityFormula($entityName, ?string $formula)`: valida ese único
  script (`FormulaEvaluatorInterface::validate()`) y lo persiste.
- `DataAccess::applyComputedFields()` ya no recibe `bool $onCreate` —
  siempre usa `$meta->formula`, tanto desde `create()` como desde
  `update()`. Es el cambio de comportamiento real que pedía Cristian: el
  mismo script se evalúa en los dos eventos, sin que el administrador
  tenga que declararlo dos veces.
- La pantalla `entity_formula.html.twig` queda con UN solo textarea
  ("Fórmula (al crear o guardar)"), sin la opción "Al crear".
- El badge "configuradas" en `entity_detail.html.twig` pasa a "configurada"
  (singular, un solo script posible ahora).

Nada de esto toca `FormulaEvaluatorInterface`/`SymfonyFormulaEvaluator` en
su forma de evaluar — sigue siendo "una línea por campo, `campo:
expresión`, evaluadas en orden, `related()` con acceso elevado" exactamente
igual que antes (docs/19). Lo único que cambió es que hay un solo script
guardado por entidad en vez de dos.

## Migración de datos — acción manual requerida en tu base real

Esto SÍ requiere `ALTER TABLE` a mano, porque cambia columnas de una
tabla existente. El SQL exacto, listo para correr, vive en
`database/migraciones/53-formula-unica-al-crear-y-guardar.sql` (regla
15 de `CLAUDE.md` — todo cambio de esquema tiene su `.sql` propio ahí, no
solo prosa acá). Resumen de lo que hace, en orden:

1. Un `SELECT` de verificación (no escribe nada): si alguna entidad tiene
   los DOS scripts cargados con contenido DISTINTO entre sí, es el único
   caso donde hace falta decidir a mano cuál conservar, porque el paso 2
   se queda con el de "Al crear" para esos casos.
2. `ALTER TABLE ... CHANGE COLUMN formula_on_create formula` — renombra,
   conserva el contenido tal cual.
3. Un `UPDATE` que rescata `formula_on_update` SOLO para las filas que no
   tenían nada en "Al crear" (para no perder una entidad que solo usaba
   "Al actualizar").
4. `ALTER TABLE ... DROP COLUMN formula_on_update` — la columna vieja ya
   no hace falta.

Si el paso 1 devolvió filas, resolvé esas a mano después (un
`UPDATE ... SET formula = '...' WHERE entity_name = '...'` puntual,
comentado al final del `.sql`) antes de asumir que la migración quedó
completa.

## Qué NO se tocó (fuera de alcance)

- El lenguaje de expresiones, `ComputedFieldFunctions`, `related()`: sin
  cambios.
- El catálogo `xplaya_entity_formula` sigue siendo independiente de
  `xplaya_entity_definition` (alcanza a cualquier entidad, de código o de
  base, gestionada o no) — solo cambió de dos columnas a una.

## Tests nuevos

`backend/tests/Integration/SchemaSynchronizerTest.php`:
- `test_a_single_formula_runs_on_both_create_and_update`: un
  `setEntityFormula()` sobre `Account`, un `create()` que dispara el
  script y un `update()` posterior que lo vuelve a disparar — sin
  configurar nada aparte para el segundo evento.
- `test_set_entity_formula_can_be_cleared`: pasar `null` borra el script;
  un `create()` posterior ya no calcula nada.
- `test_set_entity_formula_rejects_an_invalid_script_without_persisting_anything`:
  un script que referencia un campo inexistente tira `FormulaException` y
  no deja nada guardado.

## Qué falta para probarlo

- Aplicar el `ALTER TABLE`/`UPDATE` de arriba en tu base real (revisando
  antes la consulta de conflictos).
- `phpunit`/`deptrac` reales (no corren en este entorno).
- Confirmar en el navegador: `/admin/schema/entities/{Entidad}/formula`
  muestra un solo textarea, guardar una fórmula ahí la corre tanto al
  crear un registro nuevo como al editar uno existente.
