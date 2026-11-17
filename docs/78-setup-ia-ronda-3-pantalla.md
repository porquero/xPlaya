# 78 — Setup IA, ronda 3 (B051): pantalla con modo "pegar plan"

Tercera ronda de `docs/setup-ia-plan-de-implementacion.md`. Todavía sin IA: el
paso 1 (instrucción) es un aviso deshabilitado; el plan se pega a mano o se
carga uno de los ejemplos. Lo demás (validar, editar, aceptar, ejecutar) ya
funciona de punta a punta sobre el validador (R1) y el ejecutor (R2).

## Qué quedó

Menú: Administración → **Setup IA** (`ROLE_ADMIN`). Fila `menu-admin-setup-ia` en
`database/seed_demo.sql` y migración `database/migraciones/74-setup-ia-menu.sql`
para bases ya creadas.

Núcleo (`packages/xplaya-core/src/`):

| Pieza | Para qué sirve |
|---|---|
| `Admin/SetupIa/SetupPlanChecker` + `PlanCheckResult` | `check(string $json)`: parser y luego validador contra la foto actual del esquema. Una sola llamada para la pantalla. |
| `Http/SetupIa/SetupIaPayload` | Lee el cuerpo JSON de cada POST y exige el token CSRF `xplaya_admin_setup_ia`. |
| `Http/SetupIa/SetupIaRunStore` | Guarda el `PlanRun` en la sesión (`xplaya.setup_ia.run`). Sin tabla ni historial. |
| `Http/SetupIa/SetupIaPresenter` | Convierte `PlanRun`/errores en el JSON que consume la pantalla. |

Controladores en `Http/Controller/` (uno por caso de uso, todos `ROLE_ADMIN`):

| Ruta | Qué hace |
|---|---|
| `GET /admin/setup-ia` | Pantalla; restaura un plan a medias si lo hay en la sesión. |
| `POST /admin/setup-ia/validate` | Valida el texto; responde `valid`, `issues`, resumen, supuestos y lo no soportado. |
| `POST /admin/setup-ia/start` | Valida y, si es válido, crea el `PlanRun`; 422 con los errores si no. |
| `POST /admin/setup-ia/step` | Ejecuta **una** operación (o reintenta la fallida). |
| `POST /admin/setup-ia/resume` | Aplica el plan editado con `withEditedPlan()` y deja seguir; 422 si toca algo ya hecho. |
| `POST /admin/setup-ia/reset` | Descarta el plan de la sesión. |

Vista: `Resources/views/admin/setup_ia/index.html.twig` (script inline, igual que
otras pantallas de administración). Ejemplos en `Resources/setup_ia/`:
`ejemplo-carniceria.json` (válido, 12 operaciones) y `ejemplo-con-errores.json`
(a propósito con V6, V8, V9, V13 y V14; usa nombres propios —Articulo, Surtidor— para no chocar con
lo que crea el de carnicería).

## Cómo funciona la pantalla

1. **Instrucción**: deshabilitada hasta la ronda 4.
2. **Plan**: área de texto JSON. Se valida sola ~0,7 s después de dejar de
   escribir, o con "Validar". Los errores salen con el código (`V8`…) y el id de la
   operación. El botón "Aceptar y ejecutar" solo se habilita con un plan válido.
3. **Ejecución**: el navegador llama a `/step` en bucle, una operación por
   solicitud, con barra de avance y estado por operación (pendiente / ejecutando /
   hecha / fallida). Si una falla, el bucle se detiene y se desbloquea el editor.
4. **Tras un fallo**: "Reanudar con el plan editado", "Reintentar sin cambios" o
   "Plan nuevo". Las operaciones ya hechas no se pueden alterar.

Al terminar hay que recargar la página para ver las entidades nuevas en el menú.

## Ajuste al validador

En `setListColumns` y `setDetailLayout`, un campo ausente que ya falló al crearse
(esquema simulado "envenenado") se salta en silencio, igual que ya hacían las
demás operaciones: el error se muestra solo en la operación causante. Test nuevo:
`testFailedFieldDoesNotCascadeIntoListColumnsAndDetailLayout` (26 casos en el
archivo, con dos que fijan los ejemplos: el de carnicería es válido y el de errores
devuelve exactamente V6, V8, V9, V13 y V14 sobre un esquema limpio).

## Cómo se prueba (manual, en el navegador)

1. Aplica la migración 74 (o recarga `seed_demo.sql`) y limpia caché si hace falta.
2. Entra como administrador → Administración → Setup IA.
3. Ejemplo "carnicería": debe validar sin errores → "Aceptar y ejecutar" → las 12
   operaciones pasan a "hecha" → recarga y las entidades aparecen en el menú.
4. Ejemplo "con errores" (se ve igual antes o después de ejecutar el de carnicería): la lista de errores debe mostrar V6, V8, V9, V13, V14 con
   su operación y el botón de aceptar deshabilitado.
5. Fallo y reanudación: se probó con un plan que fallaba al ejecutarse (op3 chocaba con la tabla
   `xplaya_label`) y funcionó. Desde la ronda 4 ese choque se detecta al validar, así que el flujo de
   reanudar queda cubierto por `SetupPlanExecutorTest` (docs/77).
6. Comprobaciones de código: `vendor\bin\phpunit --testsuite unit`,
   `backend\vendor\bin\deptrac analyse --config-file=deptrac.yaml` (desde la raíz), `php bin/console debug:router | findstr setup_ia`.

## Verificación hecha en la sesión

`php -l` de todas las clases nuevas, JSON de los ejemplos, balance de etiquetas
Twig y `SetupPlanValidatorTest` (24/24) con el arnés mínimo. Deptrac: 0 violaciones
(verificado por Cristian). En navegador (Cristian): el ejemplo de carnicería se ejecutó completo. **Sin probar a mano todavía**: el ejemplo con errores y el flujo de fallo + reanudar.

## Arreglos de tests previos (no eran de esta ronda)

Al correr `--testsuite unit` salieron fallos que ya existían: `MenuBuilderTest` (el
doble de `MenuGatewayInterface` no tenía los 5 métodos nuevos y abortaba la suite),
`CompositeEntityMetaProviderTest` (11 tests: `DbEntityMetaProvider` pide ahora el
gateway de valores enum) y `RowMapperTest::test_format_and_pattern_can_combine_on_the_same_field`
(`toColumns` devuelve nombres de columna, no de campo). En `CompositeEntityMetaProviderTest`
hubo además tres desfases: el doble de `SmallListLayoutGatewayInterface` (firma de `save()` y forma
de `findAll()` con los flags B048), el nuevo argumento `RelationButtonLayoutGatewayInterface` del
constructor, y una aserción que suponía que un layout/list guardado conserva los campos extra
(hoy lo reemplaza entero). Resultado: `--testsuite unit` 132/132 en verde (407 aserciones).

## Limitación conocida (cerrada en la ronda 4)

El validador no conocía las tablas físicas del sistema (`xplaya_label`, `xplaya_menu_item`…): un plan
con `"table": "label"` pasaba la validación y fallaba al ejecutar. La ronda 4 lo cierra (docs/79) y por eso
el ejemplo `ejemplo-con-fallo.json` pasó a ser `ejemplo-tabla-del-sistema.json`, que ahora se rechaza al validar.
