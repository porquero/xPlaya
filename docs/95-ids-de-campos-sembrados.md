# 95 — Ids de campo sembrados por SQL que no pueden chocar

## Problema

`database/schema.sql` (§5f) y la migración 93 sembraban los campos de
`Parameter` con ids de prefijo corto: `fd-par-name`, `fd-par-detail`,
`fd-par-code`, `fd-par-value`. En una base donde otra entidad ya había usado
esos ids (en xMotor, una entidad `Parametro` borrada), el `INSERT` de varias
filas falla entero por clave primaria duplicada.

Cómo se ve:

- `Parameter` queda creada, con permisos y tabla física, **pero sin ningún
  campo**.
- Un usuario con todos los permisos no ve el botón "Nuevo":
  `EntityListPageController` calcula `canCreate` con
  `creatableFieldNames() !== []`, y sin campos esa lista siempre está vacía.
- No hay ningún aviso. El permiso parece correcto.
- Tampoco se inserta la vista lista, que va después del insert que falla.

## Qué se cambió

1. **Ids con el nombre completo de la entidad.** Todos los campos sembrados
   por SQL pasan de un prefijo corto a uno que no puede coincidir con otra
   entidad: `fd-parameter-*`, `fd-moneda-*`, `fd-account-*`, `fd-contact-*`
   (`Task` ya era `fd-task-*`; su entidad es de código y no se puede crear otra
   con ese nombre). El más largo, `fd-account-credit-limit`, tiene 23 caracteres
   y cabe en `VARCHAR(24)`. Aplicado en `database/schema.sql`, en las
   migraciones 57 y 93 y en el ejemplo `database/pruebas/aprobacion-cambio-de-cliente.sql`.
2. **Los inserts de las migraciones toleran un id repetido.** Los campos, los
   valores de lista y la vista lista de las migraciones 57 y 93 usan
   `INSERT IGNORE`: una fila repetida se salta sin dejar la entidad a medias.
   `schema.sql` no lo necesita: crea las tablas en el mismo archivo, así que en
   una instalación nueva no hay filas previas con que chocar.
3. **Migración de reparación**,
   `database/migraciones/95-ids-de-campos-sembrados.sql`, para bases ya
   afectadas.

## La reparación

Es repetible: no hay `ALTER`, y cada paso solo actúa si falta algo.

- Si `Parameter` tiene campos con los ids viejos, los pasa a los nuevos con un
  `UPDATE` acotado a esa entidad. Conserva lo que el administrador haya
  cambiado en la fila (texto de ayuda, requerido, etc.).
- Crea con `INSERT IGNORE` los campos que falten y la vista lista.

Se eligió esto en lugar de `REPLACE INTO` porque `REPLACE` borra la fila vieja
y la reescribe, perdiendo esa personalización; el resultado para una base
rota es el mismo.

Los ids de `Account`, `Contact` y `Moneda` de una base ya instalada **no se
renombran**: el id solo importa al sembrar, y una base instalada ya pasó por
eso. Renombrarlos obligaría a tocar referencias (valores de lista, trabajos de
cambio de tipo) sin ningún beneficio.

## Aviso visible cuando una entidad no tiene campos

`/admin/schema/entities/{Entidad}` muestra una alerta cuando una entidad lista
no tiene ningún campo de negocio, para que el administrador no tenga que
adivinar por qué falta el botón "Nuevo". La alerta ofrece el camino (agregar un
campo). No se agregó un aviso en el log: el catálogo se carga en cada
request y llenaría el registro.

## Pruebas

`backend/tests/Integration/SeededFieldIdsTest.php`: una base con un id
`fd-par-name` ocupado por otra entidad queda con los cuatro campos de
`Parameter` tras correr la migración; una base con los ids viejos los pasa a los
nuevos sin duplicar; y correr la migración dos veces no cambia nada.
