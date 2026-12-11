# 115 — Dependencias según el estado del registro

Una dependencia (docs/86) compara el valor de otro campo. Faltaba poder decir «solo al
crear» o «solo después de guardar»: la condición no es un campo, es el momento del
registro.

## Cómo se usa

En «Solo si el campo» de `/admin/schema/entities/{Entidad}/dependencies` la primera
opción es **Estado del registro**, con dos valores: **Recién creado** (el alta, antes de
guardar) y **Ya guardado**. Combina con cualquier efecto:

| Quiero | Efecto | Condición |
|---|---|---|
| Bloquear un campo en el alta y editarlo después | Solo lectura | Recién creado |
| Ocultar un campo en el alta y mostrarlo después | Mostrar | Ya guardado |
| Exigir un dato solo al crear | Obligatorio | Recién creado |

## Cómo funciona

Es una referencia especial, `@record` (`FieldDependency::RECORD_STATE`), con operador
`equals` y valor `new` o `saved`. El evaluador (`FieldDependencyEvaluator`) lee el estado
de la clave `@record` del registro que recibe; `DataAccess::create()` lo pasa como `new`
y todo lo demás (edición, detalle, registros relacionados) evalúa como `saved`. El
formulario recibe el estado en cada regla (`FormDependencyRules::of($meta, $estado)`) y
`app.js` lo usa igual que el valor de un campo. Sin cambio de esquema.

Un campo de solo lectura fijo sigue admitiendo solo el efecto Mostrar. Setup IA acepta
`"whenField": "@record"` con `"equals"` y `"new"`/`"saved"`.

## Efecto «Ocultar»

`DependencyEffect::Hidden` (`hidden`) oculta el campo **mientras** la condición se cumple;
es lo contrario de «Mostrar», que lo muestra solo cuando se cumple. Con las dos en el
mismo campo, «Ocultar» gana. Un campo oculto no se guarda, nunca es obligatorio y cuenta
como vacío para quien dependa de él, igual que con «Mostrar». Sin cambio de esquema
(`effect` ya es texto).
