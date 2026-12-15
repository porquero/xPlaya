# 120 — Guion de verificación manual: conectores (Fase 1)

Recorrido de punta a punta para comprobar, en un entorno real con MariaDB, lo que las pruebas unitarias no pueden: base de datos, cron, red y pantallas. Usa un sistema externo simulado, así que no toca nada de nadie. Tiempo estimado: 45 a 60 minutos.

Anota al lado de cada paso **OK** o lo que viste. Si algo falla, el paso trae dónde mirar.

## 0. Preparación

1. Haz una copia de la base de datos antes de empezar.
2. Corre las migraciones, en este orden (cada una falla si ya se corrió; salta las que ya estén):
   `120-conectores-salientes.sql`, `120b-cola-de-llamadas-salientes.sql`, `120c-retencion-de-llamadas-salientes.sql`, `120d-lecturas-programadas.sql`, `120e-conectores-en-reglas-y-setup-ia.sql`.
3. Comprueba que existen las tablas `xplaya_connector`, `xplaya_connector_operation`, `xplaya_outbound_call` (con la columna `purged_at`), `xplaya_connector_pull_state` y `xplaya_connector_pull_run`.
4. Entra como un usuario **Administrador** (casilla "Administrador" del usuario). Los conectores de red privada, como el simulado, solo los crea un administrador de plataforma.
5. Arranca el sistema simulado, en otra terminal, desde la raíz del proyecto:

```powershell
php -S 127.0.0.1:8099 database/ejemplos/conector-simulado.php
```

   Comprueba en el navegador que `http://127.0.0.1:8099/health` responde `{"ok":true}`.
6. Crea los datos de prueba, desde `/admin/schema/entities`:
   - Entidad **Ticket** con los campos: `codigoExterno` (texto corto), `estado` (texto corto), `sincronizadoAt` (fecha y hora), `prioridad` (texto corto).
   - Un registro de Ticket con `codigoExterno` = `TCK-100` y `estado` = `abierto` (lo usarás en la parte 3).

## 1. Conector y permisos

| # | Paso | Resultado esperado |
|---|---|---|
| 1.1 | Menú **Conectores** (`/admin/connectors`). | La lista abre vacía, con los botones "Lecturas programadas", "Llamadas salientes" y "Nuevo conector". |
| 1.2 | Crea el conector: nombre `tickets`, dirección `http://127.0.0.1:8099`, red **privada**, autenticación **Bearer** con el secreto `secreto-de-prueba`, ruta de prueba `/health`. | Se guarda. Al volver a abrirlo, el secreto **no** aparece (solo indica que hay uno). |
| 1.3 | Pulsa **Probar conexión**. | Muestra respuesta 200. En el registro del servidor simulado no hay error. |
| 1.4 | Intenta crear otro conector de red **pública** con `http://…`. | Lo rechaza: la red pública solo acepta https. |
| 1.5 | Intenta crear uno público con dirección `https://169.254.169.254`. | No debe poder alcanzarlo; al probar la conexión, falla con "destino no permitido". |
| 1.6 | Entra con un usuario **no administrador** sin el permiso `connectorManage`, y abre `/admin/connectors`. | Acceso denegado. Dale el permiso desde la matriz de permisos globales de su rol y comprueba que ahora entra, pero **no** puede crear un conector de red privada. |

## 2. Operación de envío y llamada saliente

| # | Paso | Resultado esperado |
|---|---|---|
| 2.1 | En el conector, **Nueva operación**, tipo **Envío**: código `cambiarEstado`, método `POST`, ruta `/tickets/{id}/estado`, parámetros `id,string` y `estado,string`, cuerpo `estado={estado}`. | Se guarda. |
| 2.2 | En la operación, usa la **vista previa** con `id=TCK-100`, `estado=cerrado`. | Muestra `POST http://127.0.0.1:8099/tickets/TCK-100/estado`, el cuerpo `{"estado":"cerrado"}` y la cabecera `Authorization` **enmascarada**. |
| 2.3 | Crea una regla en `/admin/automations`: entidad Ticket, evento `afterUpdate`, modo `atomic`, condición `estado` `changed`, y la acción de la plantilla **callConnector** con: `connector` `tickets`, `operation` `cambiarEstado`, `params` `[{"field":"id","formula":"codigoExterno"},{"field":"estado","formula":"estado"}]`, `onSuccess` `[{"field":"sincronizadoAt","formula":"now()"}]`. | La regla se guarda. El diagrama muestra "Avisar a tickets · cambiarEstado". |
| 2.4 | Prueba que la validación funciona: cambia `connector` a `inventado`, o quita el parámetro `estado`. | Rechaza la regla con un mensaje claro. Vuelve a dejarla correcta. |
| 2.5 | **Sin cron corriendo**: edita el Ticket TCK-100 y cambia `estado` a `cerrado`. | Guarda sin demorar. Si tu PHP es FPM, a los pocos segundos `conector-simulado.log` ya tiene la llamada (envío inmediato). Si no aparece, sigue al 2.6: el cron es la red de seguridad. |
| 2.6 | Corre el despachador a mano y mira el log: `php bin/console xplaya:connector:dispatch` | Informa "Enviadas: 1" (o 0 si el 2.5 ya la envió). En el log, una línea con `auth=si`, un `idem=` con un valor largo y el cuerpo `{"estado":"cerrado"}`. |
| 2.7 | Vuelve a abrir el Ticket. | `sincronizadoAt` tiene fecha (efecto de `onSuccess`). |
| 2.8 | Abre `/admin/connectors/calls`. | La llamada aparece como **Enviada**, 1 intento, con ruta, cuerpo y respuesta en el detalle. |

## 3. Fallos, reintentos y orden

| # | Paso | Resultado esperado |
|---|---|---|
| 3.1 | Crea el archivo `database/ejemplos/conector-simulado.falla` (vacío). Cambia el `estado` del Ticket a `abierto`. Corre el despachador. | "para reintentar: 1". En la pantalla de llamadas: **Esperando reintento**, con "Próximo intento" a ~1 minuto. `sincronizadoAt` no cambió. |
| 3.2 | Sin borrar el archivo, cambia el `estado` otra vez (a `en curso`) y corre el despachador. | La segunda llamada **no sale** mientras la primera siga esperando (orden por registro). El log del simulado no suma líneas. |
| 3.3 | Borra el archivo `.falla`. En la pantalla de llamadas, pulsa **Reenviar** en la primera. Corre el despachador (dos veces si hace falta). | Salen **en orden**: primero la del `abierto`, después la de `en curso`. Ambas quedan **Enviadas**. |
| 3.4 | Cambia en la operación la ruta a `/tickets/{id}/inexistente`, guarda, y cambia el estado del Ticket. Corre el despachador. | La llamada pasa directo a **Descartada** (el 404 no se reintenta). En el historial del Ticket hay un comentario de la regla avisando que no se pudo notificar. Devuelve la ruta a `/tickets/{id}/estado`. |
| 3.5 | Con una llamada **pendiente o esperando**, pulsa **Descartar**. | Queda Descartada y ya no se envía. |
| 3.6 | Desactiva el conector y cambia el estado del Ticket. Corre el despachador. | La llamada queda esperando (no cuenta como descartada). Reactiva el conector y se envía en la siguiente pasada. |
| 3.7 | **Atomicidad:** crea una regla `atomic` sobre Ticket con la acción `callConnector` seguida de una acción `reject` (con condición). Provoca el rechazo. | El guardado se rechaza y en `/admin/connectors/calls` **no** aparece ninguna llamada nueva. Borra o desactiva esa regla. |

## 4. Lecturas programadas

| # | Paso | Resultado esperado |
|---|---|---|
| 4.1 | Crea una operación tipo **Lectura programada**, código `traerTickets`, método GET, ruta `/tickets`, con esta configuración (ajusta el nombre de campos si usaste otros): | Se guarda. |

```json
{
  "schedule": "*/5 * * * *",
  "itemsPath": "data.tickets",
  "entity": "Ticket",
  "externalIdField": "codigoExterno",
  "externalIdPath": "id",
  "mapping": [
    {"field": "estado", "path": "titulo"},
    {"field": "prioridad", "path": "prioridad.codigo", "valueMap": {"1": "alta", "2": "media"}}
  ],
  "sinceParam": "desde",
  "pageParam": "pagina",
  "maxPages": 5
}
```

| # | Paso | Resultado esperado |
|---|---|---|
| 4.2 | Intenta guardar la lectura con método POST, o con un campo inexistente en `mapping`. | La rechaza con un mensaje. |
| 4.3 | Intenta nombrar `traerTickets` en una regla `callConnector`. | La regla se rechaza: es una lectura programada. |
| 4.4 | Abre `/admin/connectors/pulls` y pulsa **Leer ahora**. | Mensaje de éxito: leídos 3, creados 3. Aparecen TCK-1, TCK-2 y TCK-3 como registros de Ticket. |
| 4.5 | Revisa los registros creados. | TCK-1 con prioridad `alta`, TCK-2 con `media`. **TCK-3 sin prioridad**: el código 9 no tiene traducción y queda como **advertencia** (la corrida sale "Con avisos", con 1 advertencia). |
| 4.6 | Pulsa **Leer ahora** otra vez. | Leídos 3, creados 0, **sin cambios 3**. No hay duplicados. |
| 4.7 | Edita a mano el `estado` de TCK-1 y vuelve a leer. | Se actualiza (1 actualizado): el otro sistema manda. |
| 4.8 | Detén el servidor simulado y pulsa **Leer ahora**. | "No se pudo leer", corrida **Fallida**; no cambia ningún registro. Reinicia el servidor. |
| 4.9 | Corre `php bin/console xplaya:connector:pull`. | Informa lo que corrió o "Nada que traer ahora". Tras una lectura correcta, la pantalla muestra "Pide lo nuevo desde: …". |

## 5. Retención

| # | Paso | Resultado esperado |
|---|---|---|
| 5.1 | En la base, envejece una llamada terminada: `UPDATE xplaya_outbound_call SET finished_at = DATE_SUB(NOW(), INTERVAL 100 DAY) WHERE status = 'done' LIMIT 1;` | — |
| 5.2 | Corre `php bin/console xplaya:connector:purge --days=90`. | "Llamadas vaciadas: 1". |
| 5.3 | En la pantalla de llamadas, abre esa llamada. | Dice que el contenido se vació por antigüedad, sin cuerpo ni respuesta, y **no** ofrece Reenviar. La fila sigue ahí. |

## 6. Entrada por la API (1f)

Necesitas una credencial de servicio con permiso de leer y escribir **todos** los Ticket (`php bin/console xplaya:api-credential:create`). Cambia `TOKEN` y la dirección base.

```powershell
curl -X PUT "http://localhost:8000/api/entities/Ticket/external/codigoExterno/EXT-500" -H "Authorization: Bearer TOKEN" -H "Content-Type: application/json" -d '{"estado":"abierto"}'
```

| # | Paso | Resultado esperado |
|---|---|---|
| 6.1 | Ejecuta el comando de arriba. | 201 con `{"id": "...", "created": true}`; existe el Ticket con `codigoExterno` = `EXT-500`. |
| 6.2 | Ejecútalo otra vez, con `"estado":"cerrado"`. | 200 con `"created": false`; **sigue habiendo un solo** Ticket EXT-500, ahora cerrado. |
| 6.3 | Mándalo con `{"codigoExterno":"OTRO"}` en el cuerpo. | 400: el identificador del cuerpo debe coincidir con el de la ruta. |
| 6.4 | Crea a mano dos Ticket con el mismo `codigoExterno` y haz el PUT con ese valor. | 409 (conflicto), sin tocar ninguno. |
| 6.5 | Repite el 6.1 con una credencial sin permiso de edición. | Rechazado con el error normal de permisos. |

## 7. Setup IA

| # | Paso | Resultado esperado |
|---|---|---|
| 7.1 | En Setup IA, pega un plan con una regla `callConnector` correcta sobre Ticket (conector `tickets`, operación `cambiarEstado`). | La verificación del plan pasa. |
| 7.2 | Cambia el conector a uno inexistente, o quita un parámetro obligatorio. | La verificación lo rechaza (V17) con un mensaje que nombra el problema. |
| 7.3 | Si tienes generación con IA: pide "avisar al sistema de tickets cuando se cierre un ticket". | El plan usa `tickets`/`cambiarEstado` tal como existen, sin inventar conectores ni direcciones. |
| 7.4 | Revisa el texto enviado a la IA (el esquema actual). | Lista el conector con sus operaciones de envío y parámetros, y **no** muestra la dirección, el secreto ni la lectura `traerTickets`. |

## 7b. Fases 2 y 3: importación de CSV y tiempos

| # | Paso | Resultado esperado |
|---|---|---|
| 7b.1 | Sin el permiso global `import`, abre `/entities/Ticket/import`. | Acceso denegado (403); el listado no muestra «Importar». |
| 7b.2 | Activa `import` en el rol de prueba. En el listado de Ticket aparece «Importar». | Abre la pantalla con el selector de campo identificador. |
| 7b.3 | «Descargar plantilla», agrega 3 filas (una con un valor inválido, por ejemplo una fecha mal escrita) e impórtala. | 2 creadas, 1 rechazada con su número de fila y el motivo; los registros buenos existen. |
| 7b.4 | Vuelve a importar el mismo archivo eligiendo `codigoExterno` como campo identificador. | 0 creadas y las filas buenas actualizadas; no hay duplicados. |
| 7b.5 | Pon `codigoExterno` repetido en dos Ticket a mano y reimporta una fila con ese valor. | Esa fila se rechaza por tener más de un registro; no se actualiza ninguno. |
| 7b.6 | En Ticket, crea una fórmula `minutosRespuesta: diffMinutes(creadaAt, atendidaAt)` (dos campos fecha y hora) y guarda un registro con ambas fechas. | El campo calcula los minutos; sin fecha de término queda vacío, sin error. |
| 7b.7 | Crea un informe contador con la medida «Promedio de minutos entre dos fechas» (inicio `creadaAt`, término `atendidaAt`) y compáralo con el cálculo a mano de 3 registros; suma uno sin `atendidaAt`. | El promedio coincide y el registro sin fecha de término no lo cambia. |

## 7c. Fase 4: avisos a personas

| # | Paso | Resultado esperado |
|---|---|---|
| 7c.1 | En una regla `afterUpdate` de Ticket agrega `{"type":"notify","to":{"assigned":true},"title":"Ticket actualizado","text":"Revisa el ticket.","email":true}` y guarda un Ticket asignado a otra persona. | Esa persona ve un número en la campana; `/notifications` lista el aviso con «Abrir registro». |
| 7c.2 | Edita el mismo Ticket otra vez. | Llega un segundo aviso (otro guardado); reintentar el mismo guardado no duplica. |
| 7c.3 | «Abrir registro» desde el aviso. | Abre el Ticket y el aviso queda leído; el contador baja. |
| 7c.4 | Con `MAILER_DSN` real, corre `php bin/console xplaya:notification:send`. | La persona recibe el correo con el enlace (si `APP_URL` está puesto); la salida cuenta «Correos enviados: 1». |
| 7c.5 | Pon un `MAILER_DSN` inválido y repite 7c.1. | El aviso sigue en la bandeja; el comando cuenta «para reintentar» y más tarde «descartados». |
| 7c.6 | Una regla con `"to":{"assigned":true}` sobre un registro sin asignar. | No da error; nadie recibe aviso. |
| 7c.7 | Inicia sesión con otra persona. | No ve avisos ajenos. |

## 8. Cierre

1. Agrega al cron del servidor real, y confirma que corren: `xplaya:connector:dispatch`, `xplaya:connector:pull` y `xplaya:notification:send` cada minuto, `xplaya:connector:purge --days=90` una vez al día.
2. Borra los datos de prueba (Tickets, reglas, conector `tickets`) y los archivos `conector-simulado.log` y `conector-simulado.falla`.
3. Si algo falló, anota el paso, lo que viste y la hora; con eso se busca en `var/log` y en la tabla `xplaya_outbound_call` (columnas `error_message`, `http_status`) o `xplaya_connector_pull_run`.

## Qué se está cubriendo

| Parte | Tramo |
|---|---|
| 1 | 1a — conectores, secretos, red pública y privada, permiso |
| 2 y 3 | 1b y 1c — acción de regla, cola, orden, reintentos, descartar y reenviar, atomicidad |
| 4 | 1d — lecturas programadas |
| 5 | 1c — retención |
| 6 | 1f — entrada por la API |
| 7 y plantilla del 2.3 | 1e — editor de reglas y Setup IA |
