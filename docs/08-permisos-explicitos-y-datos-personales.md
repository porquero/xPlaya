---
title: Permisos explícitos, y por qué "dato personal" es otra cosa
fecha: 2026-09-01
estado: criterio fijado por Cristian — implementado y verificado
---

# 1. El criterio: el permiso se declara, nunca se infiere

**Un rol solo puede lo que se le concedió explícitamente.** Un usuario sin ningún rol no tiene acceso a nada — solo a entrar al sistema, si está activo. Un rol con permiso sobre una entidad pero sin ninguna fila de campo alcanza el registro y no ve un solo campo de negocio: el permiso de campo no se hereda del permiso de entidad.

La razón no es técnica sino de gobierno: **el administrador debe tener control y conocimiento de los permisos**. El sistema aplica criterios según rol; no los suple. Un administrador que no puede enumerar qué ve un rol, no sabe qué ve ese rol — y en un sistema que maneja datos de terceros eso no es un detalle de ergonomía.

El costo es real y se acepta a conciencia: cada rol tiene que enumerar cada campo que necesita. Se ve en `database/seed_demo.sql`, que ahora trae 17 bloques de concesiones en vez de cuatro filas. Esa verbosidad **es** la configuración; esconderla detrás de un default sería esconder la política.

Consecuencia de diseño que conviene tener presente para la Fase 2: cuando el Entity Manager permita crear campos, el campo nuevo nace invisible para todos hasta que el administrador lo conceda. Eso es lo correcto bajo este criterio, pero significa que la interfaz de creación de campos tiene que llevar de la mano a la concesión, o los campos nuevos van a parecer rotos.

## Cómo se protege un campo sensible

`account.creditLimit` no está protegido por ninguna marca en el campo. Está protegido por **no aparecer** en las concesiones de Sales Representative ni de Integration Service. La sensibilidad de un campo es una decisión de permisos que toma el administrador, no una propiedad que el motor deduzca.

## Corrección de rumbo

En la iteración anterior yo había cambiado esto a un esquema donde el campo declaraba su propio default (`Standard` permisivo / `Sensitive` restrictivo). El detonante fue real —con default-deny y un seed que solo concedía `creditLimit`, un Sales Representative no podía leer ni el nombre de la cuenta— pero la conclusión fue equivocada por dos motivos:

1. El seed estaba incompleto, no el criterio. La respuesta correcta era completar la configuración, que es lo que ahora hace.
2. Y sobre todo: **la política la fijas tú.** Yo debí detenerme y preguntar en vez de implementar y avisar después. Que lo haya documentado y marcado como pendiente de confirmación no lo convierte en una decisión mía que tomar.

`FieldVisibility::Sensitive` fue eliminado. Quedan tres categorías, y solo la primera se configura por rol:

| Categoría | Gobernada por `role_permission_field` | Por omisión |
|---|---|---|
| `Standard` | sí | denegado |
| `System` | no — `id`, timestamps, auditoría, `deleted` | siempre visible, nunca editable por el cliente |
| `Internal` | no — `User.passwordHash` | nunca sale de la capa de acceso |

# 2. Dato personal: otro eje, no un permiso

Tocaste un punto que no habíamos hablado, y tienes razón en que es independiente. En EspoCRM el marcado de datos personales se hace **por campo** desde el Entity Manager, y el acceso a verlos o borrarlos lo gobierna un permiso de rol **propio** ("Data Privacy permission"), distinto de los permisos CRUD y de campo ([documentación](https://docs.espocrm.com/user-guide/data-privacy/)).

Implementé la mitad declarativa: `FieldDefinition::$isPersonalData`. Es una marca ortogonal — **no** hace un campo más difícil de leer, y que un campo sea legible no dice nada sobre si es personal. `creditLimit` es comercialmente sensible y no es dato personal; `Contact.firstName` es dato personal y lo lee cualquier rol que tenga la concesión. Hay una prueba que fija justamente eso, para que nadie los vuelva a mezclar más adelante.

Campos marcados hoy — **revísalos, son una propuesta**:

| Entidad | Campos personales |
|---|---|
| `Contact` | `firstName`, `lastName`, `email`, `phone` |
| `User` | `name`, `email` |
| `Account` | ninguno (es una empresa) |

Espo marca por defecto Nombre, Teléfono y Dirección en Contact y Lead; esto sigue ese criterio con los campos que hoy existen. `title` y `accountId` los dejé fuera por ser información profesional, no identificatoria — dime si prefieres incluirlos.

## Lo que falta de este eje, y no hice a propósito

La marca por sí sola no hace nada todavía. Para que sirva faltan tres piezas, y **ninguna la voy a construir sin que la pidas**, porque cada una es una decisión de producto:

1. **Un permiso de rol propio** (`dataPrivacy` a nivel de rol, no de entidad ni de campo) que habilite ver y borrar datos personales. Requiere una columna o tabla nueva: hoy `role_permission` es por entidad y acción, y esto no es ninguna de las dos.
2. **La operación "ver datos personales" de un registro** — reúne los campos marcados de ese registro en una vista aparte, que es lo que permite responder a una solicitud de acceso.
3. **La operación de borrado** — anonimizar los campos marcados dejando el registro. En Espo exige además permiso de edición sobre esos campos, o sea que los dos ejes se componen: necesitas el permiso de privacidad *y* el permiso de campo.

Además hay una pregunta que no es técnica y que conviene contestar antes de construir: qué normativa te aplica de verdad. Para clientes chilenos es la Ley 21.719, que entró en vigencia con obligaciones bastante concretas sobre acceso, rectificación y supresión. Eso define si el borrado tiene que ser anonimización o eliminación real, y qué registro de la operación hay que conservar — y de eso depende cómo se diseñan las tres piezas de arriba. No es algo que deba resolver yo por defecto.
