---
title: Permisos globales del rol — el tercer eje
fecha: 2026-09-01
estado: mecanismo implementado y verificado; "assignment", "dataPrivacy" y "export" (docs/73, B015) están aplicados
---

# La regla que unifica los tres ejes

Tu frase —*"el permiso por defecto para cualquier parámetro de Rol, Entidad o campo es «Sin establecer», es decir, sin permisos"*— encaja con lo que ya habíamos fijado sobre herencia de campos, y creo que la forma de decirlo sin contradicción es esta:

> **"Sin establecer" no concede nada por sí mismo: difiere a lo que lo contiene. Si no lo contiene nada, deniega.**

Aplicada a los tres niveles:

| Nivel | Qué lo contiene | "Sin establecer" resuelve a |
|---|---|---|
| Permiso global del rol | nada | **denegado** |
| Entidad + acción | nada | **denegado** |
| Campo | el permiso de la entidad | **lo que dé la entidad** (que si tampoco está establecida, deniega) |

Un campo hereda porque hay algo de dónde heredar. Un permiso global no tiene padre, así que un rol que no lo menciona no lo concede. Y sigue siendo cierto lo que ya estaba: usuario sin roles, sin acceso a nada.

**Esta lectura es mía, no tuya — confírmala o corrígeme antes de que se solidifique.** Si "sin establecer" en un campo tuviera que denegar en vez de heredar, es un cambio de una línea en `FieldSecurity`, pero cambia el modelo entero de configuración.

# El catálogo

`role_permission_global` es una tabla clave/valor: `(role_id, permission, value)`, con `value` en `no | team | all | yes`. Clave/valor y no columnas en `role` porque el catálogo va a crecer, y agregar un parámetro debe ser insertar filas, no migrar una tabla — el mismo criterio que `entity_type`. Y porque la ausencia de fila es exactamente "sin establecer", que es un estado distinto de "no": un rol que calla no vota, uno que dice `no` sí.

Los ocho parámetros están declarados en `Domain/Permission/GlobalPermission.php`, con sus valores admitidos:

| Parámetro | Valores | Aplicado hoy |
|---|---|---|
| `assignment` | all · team · no | **sí** |
| `user` | all · team · no | no |
| `dataPrivacy` | yes · no | **sí** |
| `export` | yes · no | **sí** (docs/73, B015) |
| `print` | yes · no | **sí** (docs/98) |
| `lockRecord` | yes · no | **sí** (docs/103) |
| `printTemplateManage` | yes · no | **sí** (docs/104) |
| `automationManage` | yes · no | **sí** (docs/104) |
| `menuManage` | yes · no | **sí** (docs/104) |
| `massUpdate` | yes · no | no |
| `groupEmailAccount` | yes · no | no |
| `followerManagement` | yes · no | no |
| `message` | all · team · no | no |

Los declaré todos y apliqué uno solo, a propósito. El catálogo es el diseño: dejarlos escritos hace que el esquema, la lógica de fusión y la administración ya los contemplen. Aplicarlos contra funciones que no existen —no hay exportación, ni actualización masiva, ni correo, ni mensajería— sería teatro: un permiso que nadie consulta da una falsa sensación de control. `GlobalPermission::isEnforced()` dice cuál está de verdad conectado, para que nadie tenga que adivinarlo leyendo el motor.

# Cómo se fusionan entre roles

Igual que el resto del motor: **gana el más permisivo entre los roles que se pronunciaron**. Un rol que calla no vota.

De ahí sale una asimetría que conviene tener presente al configurar: **un rol que dice `no` no vetea a otro que dice `all`**. Para quitarle un permiso a un usuario hay que quitarlo de todos sus roles, o dejar de darle el rol que lo concede. Es la contracara de lo mismo que ya vimos con los campos.

Un valor fuera del dominio del parámetro —`export` guardado como `team`, por ejemplo— no se interpreta: lanza excepción. Es un error de configuración y decirlo es más útil que adivinar qué se quiso decir.

# `assignment`, el único aplicado

Es el que ya tenía sujeto en el motor, porque `DataAccess` escribe `assigned_user_id`. Ahora **dos preguntas distintas** gobiernan ese campo, y hay que responder ambas:

1. **¿Puede el actor tocar el campo?** Eso es seguridad de campo, y la resuelve `RowMapper::toColumns()` con la herencia y sus excepciones.
2. **¿A quién puede apuntarlo?** Eso es `assignment`, y lo resuelve `DataAccess::assertMayAssign()`.

- `all` — a cualquiera.
- `team` — a usuarios que compartan al menos un equipo con el actor (vía `user_team`, no `entity_team`: es la pertenencia de la *persona*, no la del registro).
- `no` o sin establecer — solo a sí mismo.

Asignarse a uno mismo siempre se puede: eso es exactamente lo que significa `no`. Por eso un rol que nunca menciona asignación queda auto-asignándose, que es el default correcto.

En el seed: Account Manager tiene `team` (reparte cuentas entre los reps de sus equipos), Administrator tiene `all`, Integration Service tiene `no` explícito, y Sales Representative y Finance Analyst están ausentes a propósito — sin establecer, o sea solo a sí mismos.

# `dataPrivacy`, el segundo aplicado

Gobierna las dos operaciones de docs/08 §2: `viewPersonalData()` y `anonymizePersonalData()` (`Access\DataPrivacy`). A diferencia de `assignment`, que compone con la seguridad de campo para una sola pregunta (a quién se puede asignar), `dataPrivacy` compone distinto según la operación — ver no compone con nada más (se salta ACL de fila y de campo), borrar sí compone con el permiso de edición de cada campo. Ese detalle es de docs/08 §2, no de este documento: aquí solo constaba el permiso, ahí vive la lógica que lo consume.

Sigue concedido solo a Administrator en el seed. Ley 21.719 (Chile) fue la que definió que el borrado es anonimización, no eliminación real, y que cada operación queda auditada — ver docs/08 §2 para el resto de las decisiones.

# `export`, el tercer aplicado

(B015, docs/73) Gobierna `Http\Controller\EntityExportController` (`GET /entities/{type}/export`): el CSV descargable de un listado, con la misma búsqueda ('q'), el mismo ACL de fila/campo y las mismas columnas de `layout/list` que ya usa la pantalla `/entities/{type}` - la única pregunta nueva que este permiso agrega es si al actor se le permite sacar esos datos del sistema como archivo, algo que ni el acceso de Lectura ni ningún otro permiso de entidad responde. Ver docs/73 para el resto del diseño (paginado en lotes, formato del CSV).

A propósito, el seed NO le da `export` a ningún rol, ni siquiera Administrator - "sin establecer" deniega, igual que cualquier otro permiso global, y `GlobalPermissionTest::test_not_set_grants_nothing_because_nothing_encloses_it()` ya fija esto contra Administrator (usa `Export` como el permiso que "ningún rol del sistema declara"). Se activa por rol desde `/admin/permissions/roles/{role}`, la misma pantalla que ya lista los ocho parámetros - no hace falta ninguna migración para habilitarlo.

# Lo que sigue pendiente

Los otros cinco parámetros (`user`, `massUpdate`, `groupEmailAccount`, `followerManagement`, `message`) esperan a que exista la función que gobiernan.


# `print`, el cuarto aplicado

(docs/98) Gobierna `Http\Controller\EntityPrintController` (`GET /entities/{type}/{id}/print/{templateId}`) y el botón "Imprimir" del detalle: generar el PDF de un registro con una plantilla de impresión. Compone con el acceso de Lectura: hace falta `print` Y poder leer ese registro, y la plantilla solo ve lo que el actor que imprime puede leer (los campos enmascarados para su rol salen vacíos). La vista previa de `/admin/print-templates` es de `ROLE_ADMIN` y no usa este permiso.

Como `export`, el seed no se lo da a nadie: se activa por rol desde `/admin/permissions/roles/{role}`.
