---
name: revisar-ux
description: Revisa la experiencia y la calidad visible de xPlaya (nombres en vez de IDs, español neutro con tuteo, ejemplos genéricos, permisos reflejados en los botones) y corrige lo que encuentre. Úsala después de construir o cambiar una pantalla, o cuando se pida "revisar la interfaz".
---

# Revisar la experiencia de usuario

Delega la revisión al agente `qa-ux` para que no haga falta reportar cada detalle a mano.

## Cuándo usarla

- Al terminar un cambio que toque vistas Twig, `backend/assets/app.js`, mensajes al usuario o prompts visibles.
- Cuando se pida revisar la interfaz, un barrido de textos o una validación antes de dar algo por cerrado.

## Pasos

1. Identifica qué cambió: `git status` y `git diff --stat`. Si no hay cambios pendientes, pregunta qué pantallas o carpetas revisar.
2. Lanza el agente `qa-ux` con una indicación concreta: qué archivos o pantallas revisar y, si hay una instancia local, con qué entidades y datos de prueba mirarlas.
3. Lee su informe. Lo que corrigió ya está en el árbol de trabajo; lo que dejó sin tocar es una decisión pendiente para quien la pidió.
4. Confirma que no rompió nada: `php -l` sobre lo tocado, `lint:twig` y `cd backend && vendor/bin/phpunit tests/Unit`.
5. Resume al usuario lo corregido y lo pendiente. No hagas commit hasta que lo pida.

## Criterios que aplica el agente

Español neutro con tuteo; ejemplos genéricos; nombre en vez de ID (usando `Http\RecordLabel`); botones coherentes con los permisos; sin referencias a `docs/NN` en textos visibles. La lista completa está en `.claude/agents/qa-ux.md`.
