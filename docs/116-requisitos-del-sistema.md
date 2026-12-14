# 116 — Requisitos del sistema en Configuración general

Al subir xPlaya a un servidor, Setup IA falló porque el límite de tiempo de PHP era menor
que lo que tarda la IA en responder; subir `max_execution_time` a 180 lo resolvió. En vez de
descubrir estos límites uno por uno, `/admin/settings` trae al final la tarjeta **Requisitos
del sistema**.

## Qué revisa

| Grupo | Revisión | Estado si falla |
|---|---|---|
| PHP | Versión ≥ 8.2 | Error |
| Extensiones | `pdo_mysql`, `mbstring`, `dom`, `xml`, `ctype`, `json`, `openssl`, `curl` | Error |
| Extensiones | `gd`, `intl`, `zip`, `bcmath`, `opcache` | Aviso |
| Límites | `max_execution_time` ≥ 180 s (0 = sin límite) | Aviso |
| Límites | `set_time_limit` no desactivada | Aviso |
| Límites | `memory_limit` ≥ 256M | Aviso |
| Límites | `upload_max_filesize` y `post_max_size` ≥ 8M | Aviso |
| Carpetas | `var/cache` y `var/log` con permiso de escritura | Error |
| Carpetas | `var/files` (se crea sola si su carpeta madre admite escritura) | Aviso |
| Entorno | `prod` con depuración encendida | Aviso |

Una revisión correcta se muestra en una línea; las que fallan agregan debajo qué se pierde y
cómo corregirlo. Solo lee el entorno de PHP: nunca cambia nada, y los límites de PHP los
modifica el proveedor de hosting o el `php.ini`. El botón «Revisar de nuevo» recarga la
tarjeta después de corregir algo.

## Dónde está

`Admin/SystemRequirements.php` (PHP puro; `native()` lee el PHP real y el constructor recibe
cierres para poder probarlo), `Http/Controller/SystemSettingsPageController.php`
(`requirementsView()`) y `Resources/views/admin/settings/_requirements.html.twig`. Sin cambio
de esquema; la migración `116-requisitos-del-sistema.sql` solo trae etiquetas en inglés.
