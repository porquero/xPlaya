# 99 — Cabeceras de seguridad (reporte ZAP del 2026-12-03)

Un escaneo con OWASP ZAP contra la instancia local dio 3 alertas, ninguna de inyección (SQL, XSS, plantillas, comandos, rutas: todas las reglas activas pasaron).

| Alerta | Acción |
|---|---|
| Content Security Policy no establecida (media) | `Http/EventListener/SecurityHeadersListener` agrega una política en cada respuesta: solo mismo origen, sin `object`, `frame-ancestors 'self'`, formularios solo al propio sitio. Mantiene `'unsafe-inline'` en scripts y estilos porque las pantallas usan ambos y el import map carga módulos `data:`; endurecerlo con nonces es un trabajo aparte. |
| Falta cabecera anti-clickjacking (media) | `X-Frame-Options: SAMEORIGIN` (los modales embeben páginas propias en iframes). Además `X-Content-Type-Options: nosniff` y `Referrer-Policy`. |
| PHP con vulnerabilidades conocidas (alta) | La cabecera `X-Powered-By` ya no se envía (`backend/public/index.php`). La versión (8.5.10) es del servidor: actualizar PHP en el despliegue real. |

Un controlador que ya fije alguna de estas cabeceras la conserva.
