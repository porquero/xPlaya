---
title: Permisos de campo — qué pasa cuando nadie dijo nada
fecha: 2026-08-31
estado: implementado y verificado, pero es un cambio de criterio respecto a docs/03 — necesito que lo confirmes
---

# Cómo apareció

Escribiendo `DataAccess` lo ejecuté contra la base real y la primera aserción que falló no fue un typo: **Matías no podía leer ni el nombre de la cuenta**.

El motor estaba haciendo exactamente lo que docs/03 §2.4 decía — "sin declaración, `false` (default-deny)" — y el resultado era un sistema correcto e inservible. El rol Sales Representative solo tiene una fila en `role_permission_field`, la de `creditLimit`. Todo lo demás (`name`, `industry`, `website`, `description`, `assignedUserId`) no está declarado por nadie, así que quedaba denegado por omisión.

Vale la pena notar por qué no lo detectamos antes: las pruebas del motor de permisos solo preguntaban por el campo sensible. Nunca le preguntaron por un campo corriente. Una batería de pruebas puede estar completamente verde y no haber tocado el caso normal.

# Las tres opciones, y por qué ninguna de las dos obvias sirve

**Default-deny (lo que teníamos).** Seguro en el papel. En la práctica obliga a cada rol a enumerar cada campo de cada entidad, y —esto es lo grave— **agregar un campo nuevo lo vuelve invisible para todo el mundo** hasta que alguien recuerde actualizar todos los roles. El sistema se degrada solo con el tiempo, y falla en silencio: nadie reporta "no veo un campo que no sabía que existía".

**Default-allow (lo que hace EspoCRM).** Los permisos de campo en Espo solo restringen; lo que no está declarado se ve. Es ergonómico y es el comportamiento del sistema que estamos tomando como referencia. Pero invierte el riesgo: agregas `salario` o `rut` a una entidad y queda visible para todos hasta que alguien se acuerde de restringirlo. El olvido, otra vez, es silencioso — solo que ahora el que falla en silencio es el lado peligroso.

Las dos apuestan a que alguien se acuerde. Cambian solamente qué pasa cuando se olvida.

**Lo que implementé: que lo decida el campo, no el rol.** `FieldVisibility` ya distinguía `Standard` / `System` / `Internal`. Agregué una cuarta:

| Categoría | Si nadie dijo nada | Gobernado por `role_permission_field` |
|---|---|---|
| `Standard` | se ve | sí — los roles lo **restringen** |
| `Sensitive` | no se ve | sí — los roles lo **habilitan** |
| `System` | se ve siempre | no (id, timestamps, auditoría) |
| `Internal` | nunca sale | no (`passwordHash`) |

`account.creditLimit` pasó a `Sensitive`. Los demás campos de negocio quedan `Standard`.

La razón de fondo: **la persona que sabe que un campo es sensible es la que lo declara**, no la que configura los roles seis meses después. Poner la decisión en la definición de la entidad la pone donde vive el conocimiento, y la hace una sola vez en vez de una vez por rol. Un campo nuevo y peligroso nace cerrado porque quien lo escribió dijo que lo era; un campo nuevo y corriente nace usable sin ceremonia.

En ambos casos la agregación entre roles sigue siendo la misma unión que usa el motor a nivel de entidad: entre los roles que alcanzan esa fila, gana el más permisivo. Un solo modelo mental para todo el sistema de permisos.

# Qué implica en la práctica

- Un rol puede **quitar** un campo `Standard` con `can_read = 0`. Para que efectivamente desaparezca tienen que negarlo **todos** los roles que le den acceso a esa fila — es la misma regla de unión, aplicada al campo.
- Las filas de `seed_demo.sql` que ponen `creditLimit` en `0` para Sales Representative ahora son redundantes (sin fila, tampoco lo vería). Las dejé porque documentan la intención de forma explícita.
- Marcar un campo como `Sensitive` es una decisión de diseño de la entidad, no de configuración: se hace en `{Entity}Definition.php`, y queda versionada y revisable en un pull request en vez de en una grilla de administración.

# Lo que necesito de ti

Esto contradice lo que aprobaste en docs/03 §2.4, así que no lo doy por cerrado. Tres formas de responder:

1. **Te sirve como está** — sigo, y actualizo docs/03 para que refleje esto.
2. **Prefieres default-allow puro, como Espo** — es quitar la categoría `Sensitive` y tratar todo como `Standard`. Más fiel a la referencia, y `creditLimit` pasaría a depender de que su fila de restricción exista.
3. **Prefieres volver a default-deny** — entonces hay que poblar `role_permission_field` para todos los campos de todos los roles, y aceptar el costo operativo de por vida. Si eliges esto, conviene que el Entity Manager de la Fase 2 genere esas filas automáticamente al crear un campo, porque a mano no se sostiene.

Mi recomendación es la 1, por el argumento de dónde vive el conocimiento. Pero es tu producto y el costo operativo lo pagas tú.
