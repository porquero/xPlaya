<!--
PLANTILLA. Copia este archivo como `CLAUDE.md` en la raíz del proyecto que
extiende xPlaya y reemplaza cada {{marca}}. Borra este comentario.

Commit de la base con que se generó esta plantilla: 5b02d9b
-->

# {{Nombre del proyecto}} — instrucciones para asistentes de IA

Este proyecto **extiende la base xPlaya** (motor CRM sobre Symfony 7.4 LTS, sin ORM, con permisos granulares por rol). Una instancia por cliente: {{cliente / vertical}}.

**Base usada:** commit `{{hash de la base con que se copió la documentación}}` de `{{URL del repositorio de la base}}`.

## Cómo usar la documentación de la base

La base entrega su propia documentación para que no tengas que leer su código fuente. Está en estas rutas del proyecto (si el proyecto es un clon de la base ya existen; si es aparte, cópialas con las **mismas rutas**):

| Archivo | Para qué |
|---|---|
| `docs/EXTENDING.md` | Arquitectura, flujo de una petición, API pública, convenciones y lo que **no** existe. **Léelo primero.** |
| `docs/CODEMAP.md` | Índice de clases, interfaces y enums con archivo y línea. Busca aquí un símbolo antes de abrir un archivo. |
| `docs/manual-formulas.md`, `docs/manual-impresion.md` | Fórmulas y plantillas de impresión. |
| `.claude/skills/` | Recetas: `crear-entidad`, `agregar-campo`, `agregar-endpoint`, `configurar-permiso`, `comportamiento-al-guardar`. |

Reglas de uso:

1. **Antes de implementar, identifica si el requerimiento es una receta.** Si lo es, sigue la skill paso a paso; no improvises otro camino.
2. **Usa solo la API pública.** Lo que lleva `@api` (marcado con ★ en `CODEMAP.md`) es contrato. Cualquier otra clase del núcleo puede cambiar sin aviso: no la importes.
3. **No abras el código del núcleo** para entender cómo funciona algo que `EXTENDING.md` ya explica. Ábrelo solo si la documentación dice "inferido", no cubre el caso, o contradice lo que ves. En ese caso, **dilo** en tu respuesta.
4. **Lo marcado _(inferido)_ no es un hecho verificado.** No lo presentes como tal ni construyas sobre él sin comprobarlo.
5. **Si la documentación y el código no coinciden, manda el código.** Avisa de la discrepancia para corregir la documentación.
6. **No inventes API.** Si algo no aparece en `CODEMAP.md`, no existe; no supongas métodos ni eventos. En particular: **no hay hooks ni eventos de dominio** (usa reglas automáticas o ve `comportamiento-al-guardar`). Antes de programar algo, revisa en `EXTENDING.md` §1.1 si ya se resuelve configurando.
7. **Comprueba la antigüedad.** Si la base avanzó desde `{{hash}}`, ejecuta `git log {{hash}}..HEAD -- packages/xplaya-core/src` en el repositorio de la base y revisa los cambios antes de fiarte de un número de línea.

## Reglas que no se negocian

(Resumen; el detalle y los números están en `docs/EXTENDING.md` §6.)

- Todo dato pasa por `DataAccessInterface`. **Nada de SQL propio** ni de inyectar la conexión o el PDO: el contenedor no compila.
- **Nunca edites `packages/xplaya-core/`.** Lo propio del cliente va en `backend/src/Custom/`. Para cambiar comportamiento del núcleo, decora el servicio.
- Desde `Custom` solo se importan `Access`, `Schema` y `Security` del núcleo. Nada de `Admin`, `Http`, `Infrastructure` ni `Command`.
- Los permisos son del motor. No los reimplementes en un controlador ni en un decorador.
- Sin llaves foráneas. Borrado lógico (`deleted = 1`), nunca `DELETE`.
- Nombre lógico en camelCase, columna en snake_case, nunca una columna escrita a mano fuera de la capa de persistencia.
- Todo cambio de esquema físico que no hagas por el Entity Manager va como `.sql` propio en `database/migraciones/`, con una nota de que no es idempotente.
- Ningún comentario, excepción ni texto de interfaz cita un archivo de `docs/`.
- Código, tablas, columnas y comentarios de código en inglés. Documentación y texto de interfaz en español, con tuteo.

## Cómo trabajar

- **Si un requerimiento admite dos lecturas, pregunta.** La política de producto la decide {{responsable del producto}}; no la infieras. Si tomas una decisión por tu cuenta, márcala como "lectura mía, pendiente de confirmación".
- **Un cambio pequeño a la vez.** Plan corto primero; espera la aprobación antes de un cambio grande.
- **No hagas commit** salvo que se pida. No toques `backend/.env` ni `backend/.env.local`.
- **No escribas scripts de automatización** salvo que se pidan.
- Al terminar, indica **qué probar en el navegador** y qué dejaste sin verificar.

## Verificar

Desde `backend/`:

```
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration
```

Desde la raíz: `backend/vendor/bin/deptrac analyse --config-file=deptrac.yaml`. Si cambias el constructor de un servicio, borra `backend/var/cache/test`. Tras un despliegue, `php bin/console cache:clear` (el catálogo de esquema se guarda en caché y un cambio de código no la vacía).

## Específico de este proyecto

{{Entidades propias, integraciones, convenciones de nombres del cliente, decisiones ya tomadas. Si no hay, borra esta sección.}}
