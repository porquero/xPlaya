# 113 — Reglas automáticas programadas (cron)

Una regla puede correr sola a ciertas horas, sin que nadie guarde nada.

## Cómo funciona

- Evento nuevo `scheduled`. Siempre modo `eventual`: cada registro se procesa en su propia transacción.
- Columnas nuevas en `xplaya_automation_rule`: `schedule` (cron de 5 campos), `repeat_policy` (`once`/`daily`/`each_run`), `next_run_at` y `last_run_at` (UTC). `xplaya_system_setting.scheduler_last_tick` guarda el latido del planificador. SQL en `database/migraciones/113-reglas-programadas.sql`.
- El servidor llama cada minuto a `php bin/console xplaya:automation:run-scheduled`. El comando (`Command/RunScheduledRulesCommand`) registra el latido y llama a `Access/Automation/ScheduledRuleRunner::runDue()`.
- `runDue()` toma las reglas vencidas y las adelanta a su próximo momento con `claimScheduledRun()` (un `UPDATE` condicionado a `next_run_at`: solo un proceso gana). Después recorre los registros de la entidad en lotes de 500, hasta 5.000, como actor Sistema, y entrega cada uno a `AutomationEngine::runScheduled()` con un `RecordChange` de tipo `ChangeKind::Scheduled` (antes = después = el registro actual).
- Si el servidor estuvo caído, la regla corre una sola vez al volver; no recupera los momentos perdidos.

## Cuántas veces por registro

La `trigger_key` del disparo hace que `xplaya_automation_run` (único por regla, registro y clave) impida repetir:

| Política | Clave | Efecto |
|---|---|---|
| `once` | `once` | Una sola vez por registro, para siempre. |
| `daily` | `day:AAAA-MM-DD` (zona de la instancia) | Como máximo una vez al día. |
| `each_run` | `slot:<momento previsto>` | Cada vez que llega la hora. |

## Validación

`AutomationRuleValidator`: una regla programada debe ser eventual y no admite `changed`, `notChanged`, `was` ni `wasNot` (no hay un guardado anterior). Para condiciones de tiempo se usa la fórmula `now() > campoFecha`. `AutomationAdministrator` exige una expresión cron válida (`ScheduleCalculatorInterface`, implementada con `dragonmantank/cron-expression`) y calcula `next_run_at` en la zona horaria de Configuración general.

## Zona horaria

La programación se escribe y se muestra en la zona horaria de Configuración general (si no hay, la del servidor). Internamente `next_run_at` y `last_run_at` se guardan en UTC y se convierten al mostrarlos.

## Pantallas

- Formulario de regla: opción «Programada», lista de programaciones comunes, expresión editable, política de repetición, próxima y última ejecución.
- Lista de reglas: próxima ejecución, botón «Ejecutar ahora» (`/admin/automations/{id}/run-now`) y un aviso si el planificador lleva más de 5 minutos sin correr.
- Setup IA: `addAutomationRule` acepta `schedule` y `repeatPolicy`; el validador los exige y el prompt los explica.

## Instalación del cron

```
* * * * * cd /ruta/al/proyecto/backend && php bin/console xplaya:automation:run-scheduled
```

En cPanel, una tarea cron con esa línea.

## Límites conocidos

- Recorre todos los registros de la entidad y filtra con las condiciones en PHP; con más de 5.000 registros la ejecución se corta y lo informa en la salida del comando.
- No hay funciones de fecha para sumar días; solo se compara con `now()`.
