# 124 — Avisos a personas (Fase 4)

Una regla puede avisar a una persona sin que esta tenga que mirar el sistema: el aviso queda en su **bandeja** (campana con contador en la barra superior) y, si la regla lo pide, también le llega por **correo**.

## Qué se construyó

- Acción de regla `notify`:

  ```json
  {"type": "notify",
   "to": {"assigned": true, "users": ["id"], "teams": ["id"], "roles": ["id"], "usersFormula": "expresión"},
   "title": "Texto" | "titleFormula": "expresión",
   "text": "Detalle" | "formula": "expresión",
   "email": true}
  ```

  `to` lleva al menos un destinatario; todos se juntan sin repetir. Solo reciben avisos las personas activas (no las credenciales de servicio). Máximo 200 personas por aviso.
- **Idempotencia:** la llave es regla + registro + disparo + paso + persona, igual que en las llamadas a conectores: si la misma regla se ejecuta dos veces para el mismo guardado, cada persona recibe un solo aviso.
- **Atómico con el guardado:** el aviso se escribe en la misma conexión del guardado, así que una regla atómica que falla no deja avisos a medias.
- **Bandeja:** `/notifications` (sin leer / todos, «Abrir registro», «Marcar como leído», «Marcar todos»). Cada persona ve solo los suyos. El enlace «Abrir registro» respeta los permisos del registro.
- **Correo:** `xplaya:notification:send` (cron, cada minuto) envía los correos pendientes con Symfony Mailer, reintenta con espera creciente (1 min, 5 min, 15 min, 1 h, 6 h) y se rinde después del último reintento; el aviso sigue en la bandeja. También retira los avisos leídos de más de 90 días (`--keep-days`).
- **Escalamiento:** no hay pieza nueva: una regla programada (cron) con una condición de plazo vencido (funciones de fecha de la Fase 3) y una acción `notify` hacia el nivel superior.
- Setup IA conoce la acción (sección de acciones de `prompt-contexto.md`); el editor de reglas tiene su plantilla.

## Configuración de la instancia

En el `.env` del backend:

| Variable | Para qué |
|---|---|
| `MAILER_DSN` | Servidor de correo, por ejemplo `smtp://usuario:clave@servidor:587`. Por defecto `null://null`: no se envía nada, pero los avisos llegan a la bandeja. |
| `MAILER_FROM` | Dirección desde la que salen los correos. |
| `APP_URL` | Dirección pública de la instancia; con ella el correo lleva el enlace al registro. Vacía = sin enlace. |

Base existente: ejecutar `database/migraciones/123-avisos-a-personas.sql` (tabla `xplaya_notification` y etiquetas en inglés) y agregar al cron `php bin/console xplaya:notification:send` cada minuto.

## Seguridad

- El texto del aviso lo escribe quien redacta la regla y se entrega **aunque la persona no pueda leer el registro** (una alerta debe llegar); por eso el título y el detalle no deben incluir datos que esa persona no deba ver. El enlace al registro sí aplica sus permisos.
- Una persona solo lee y marca sus propios avisos.

## Qué queda fuera (decisiones)

- **Notificaciones push al navegador/celular:** requieren claves VAPID y un service worker; van junto con la PWA de la Fase 5.
- **Botones de acción dentro del aviso:** no; el aviso lleva al registro, donde ya están los botones de acción de las tareas.
- **Retención configurable por pantalla:** hoy un parámetro del comando (90 días por defecto).
- SMS y WhatsApp: conectores de la Fase 1.
- Sin probar contra MariaDB ni un servidor de correo real (pruebas de unidad con almacenes en memoria).

Piezas: `Access/Notification/{Notifier,EmailDispatcher,NotificationRow,PendingEmail}.php`, `Access/Contract/{NotificationGateway,MailSender}Interface.php`, `Infrastructure/Persistence/PdoNotificationGateway.php`, `Infrastructure/Mail/SymfonyMailSender.php`, `Command/SendNotificationEmailsCommand.php`, `Http/Controller/Notification{sPage,Read}Controller.php`, `Http/Twig/NotificationExtension.php`, `Resources/views/notifications/list.html.twig`, `database/migraciones/123-avisos-a-personas.sql`.
