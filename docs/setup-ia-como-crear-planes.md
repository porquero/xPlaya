# Cómo crear un plan de Setup IA con un chat

## Qué archivo usar

**Uno solo: [`setup-ia-prompt-autonomo.md`](setup-ia-prompt-autonomo.md).** Ya incluye qué puede hacer xPlaya y el formato del plan. No adjuntes los demás documentos.

## Con tu instalación a mano

Usa la pantalla **Setup IA** (`/admin/setup-ia`): escribe el requerimiento en «1. Instrucción» (máximo 4.000 caracteres) y presiona **Generar plan con IA**. Es la mejor opción, porque la IA recibe el esquema real de la instancia. Requiere tener el proveedor de IA configurado en `/admin/settings`.

## Con un chat externo

1. Abre un chat nuevo con el LLM que prefieras.
2. Copia todo lo que está **debajo de la línea `---`** de `setup-ia-prompt-autonomo.md` y pégalo como instrucciones del chat (o como primer mensaje).
3. Entrega el requerimiento y di qué existe hoy, porque el chat no ve tu instalación:

   ```text
   Requerimiento: [qué se quiere administrar, qué datos, relaciones, cálculos y avisos]

   Instalación: [«instancia nueva», o las entidades y campos que ya existen]
   Roles: [ids de los roles, si el plan incluye tableros por rol]
   Sistemas externos ya conectados: [nombres, o «ninguno»]
   Moneda base: [código, o «sin configurar»]
   ```

4. Revisa `supuestos` y `noSoportado` en la respuesta.
5. Copia el JSON, pégalo en «2. Plan» de la pantalla Setup IA y presiona **Validar**.
6. Si hay errores, pégalos en el mismo chat y pide el plan corregido.
7. Cuando valide, presiona **Aceptar y ejecutar**. Los cambios de esquema no se pueden deshacer: pruébalo antes en una instancia de prueba.

Un plan admite hasta 10 entidades nuevas y 60 operaciones. Si el requerimiento es mayor, pide que lo divida en etapas.

## Archivos opcionales, según el caso

| Situación | Archivo |
|---|---|
| Tienes notas, correos o actas sin ordenar | [`plantilla-prompt-requerimientos-setup-ia.md`](plantilla-prompt-requerimientos-setup-ia.md), en un chat aparte y antes del paso 1. Entrega un requerimiento ordenado y las dudas para el cliente. |
| Quieres saber si algo es factible programando, no solo configurando | [`EXTENDING.md`](EXTENDING.md) |

Los demás documentos `setup-ia-*` son de referencia para quien desarrolla xPlaya: no hacen falta para crear planes.

## Mantener el prompt al día

`setup-ia-prompt-autonomo.md` es generado y no se edita a mano. Después de cambiar lo que Setup IA sabe hacer, regenéralo:

```powershell
php scripts/generar-prompt-setup-ia.php
```
