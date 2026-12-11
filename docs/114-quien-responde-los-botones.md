# 114 — Quién puede responder los botones de acción

Los botones de acción (campo `actions`) se ofrecen desde una regla automática. Hasta
ahora quién podía pulsarlos lo decía un permiso global del rol («Responder botones de
acción»), igual para todos los botones. Ahora lo decide **la regla que los ofrece**.

## Cómo se configura

La acción `updateRecord` que asigna la lista de botones admite `answerBy`:

| `answerBy` | Quién responde |
|---|---|
| (omitido) | Solo los administradores (por seguridad). |
| `{"all": true}` | Cualquiera que pueda leer el registro. |
| `{"roles": ["id"], "users": ["id"]}` | Esos roles y esos usuarios (unión). |
| `{"usersFormula": "assignedUserId"}` | Lo que dé la expresión al ofrecer: un id de usuario o una lista (por ejemplo el usuario asignado, o un aprobador de `Parameter` vía `lookup`). |

Los administradores de plataforma y el actor Sistema (las reglas) siempre pueden. Una
fórmula que no encuentra a nadie deja a los administradores solos, nunca a todos.
Un botón puede tener audiencia propia con la celda `campo.codigo.who`
(`admins`, `all` o `role:ID,user:ID`).

## Dónde se guarda

En la propia fila de cada botón, columna implícita `who` (`MatrixColumn::ACTION_WHO`),
resuelta **al ofrecer**: editar la regla después no cambia quién puede responder una
pregunta ya abierta. No hay cambio de esquema (es JSON dentro del campo).

## Dónde se aplica

* `DataAccess::assertMayAnswer()`: al elegir un botón se compara el actor con la
  audiencia de ese botón (`ActionAudience::allows()`); nadie salvo un administrador puede
  cambiar la audiencia de un botón, y una respuesta no puede cambiar nada más que cuál
  botón se eligió.
* Detalle del registro: solo se pintan los botones que la persona puede pulsar; si no
  puede ninguno, ve la pregunta sin botones.
* Leer el registro sigue siendo requisito.

## Compatibilidad

Los botones ofrecidos antes de este cambio no traen audiencia: siguen exigiendo el permiso
global `actionAnswer`, igual que los botones antiguos de lista (`actionsTarget`). Ese
permiso queda solo para eso y su etiqueta lo dice.

## Setup IA

La validación V17 rechaza un plan cuyas reglas ofrecen botones sin `answerBy`: la
audiencia se decide siempre de forma explícita. Los ids de rol y usuario se escriben por
ahora como ids internos; un selector por nombre queda para otra ronda.
