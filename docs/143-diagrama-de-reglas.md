# 143 - Diagrama BPMN de las reglas automáticas

## Qué es

En la edición de una regla, una tarjeta dibuja el proceso al que pertenece: todas
las reglas de la entidad que corren en el mismo momento (crear, modificar, borrar
o una misma programación), en orden de ejecución, con la actual resaltada.

## Correspondencia con BPMN

- Momento: evento de inicio condicional (o de temporizador si es programada).
- Reglas atómicas: subproceso transaccional «Mientras se guarda»; las eventuales,
  un subproceso «Después de guardar».
- Regla: subproceso expandido con su nombre. Condiciones: compuerta exclusiva.
- Acciones: tareas de servicio o de envío; `forEachRelated`: subproceso de
  instancia múltiple secuencial; `reject`: fin de error, recogido por un evento
  en el borde de la transacción («No se guarda»).
- Reglas que otra entidad activa en cadena: subproceso contraído «Reglas de X»,
  hasta tres niveles y sin repetir una regla ya dibujada en la rama.

## Decisiones

- El servidor (`Http/AutomationDiagram.php`) genera BPMN sin posiciones; el
  navegador las calcula con `bpmn-auto-layout` y dibuja con `bpmn-js` en modo
  lectura. Se editan las reglas en su formulario, no en el diagrama.
- El orden se cambia con flechas (`POST /admin/automations/{id}/move`), solo
  entre reglas del mismo momento y modo. Las programadas no se ordenan.
- Las acciones de bloqueo, comentario y avisos no encadenan reglas.

## Dependencias y licencia

`bpmn-js` exige que la marca de agua de bpmn.io se vea completa y sin tapar en
todo diagrama. No se debe ocultar con CSS. `bpmn-auto-layout` es MIT.

Se instalan por AssetMapper; `min-dash` y `bpmn-moddle` se fijaron a mano porque
la resolución automática traía versiones anteriores a las que pide `bpmn-js`.
En cada instalación: `php bin/console importmap:install`.

Base existente: `database/migraciones/143-diagrama-de-reglas.sql` (solo etiquetas).

## Vista propia

El diagrama vive en `/admin/automations/{id}/diagram`, no en la edición de la regla. Las acciones de cada fila del listado son íconos.

Solo se diagraman reglas activas: una desactivada no tiene diagrama ni aparece en el de otra.

## Listado agrupado

El listado de reglas las agrupa por entidad y momento (`AutomationDiagram::groups()`); una regla «crear o modificar» une ambos momentos en un grupo. Dentro del grupo se muestran y ordenan según la ejecución (atómicas primero), y cada fila tiene «Ver en diagrama».
