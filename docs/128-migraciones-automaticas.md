# 128 — Migraciones automáticas (`xplaya:migrate`)

Symfony no trae un sistema de migraciones propio; el estándar es Doctrine
Migrations, pero exige clases PHP y no respeta nuestra convención de `.sql`
sueltos (regla 15). Se construyó un comando propio, pequeño, sobre esos mismos
archivos.

## Uso

```
php bin/console xplaya:migrate --status      # qué falta, sin ejecutar
php bin/console xplaya:migrate               # aplica las pendientes (pregunta por el respaldo)
php bin/console xplaya:migrate -n            # para el script de deploy: sin preguntar
php bin/console xplaya:migrate --baseline    # marca todas como aplicadas SIN ejecutarlas
php bin/console xplaya:migrate --baseline=127-reglas-de-seleccion.sql   # hasta ese archivo, inclusive
```

**Primera vez en una base existente** (o en una instalada desde `schema.sql`,
que ya está en su forma final): `--baseline` una sola vez. Sin eso el comando
se niega a correr, para no intentar recrear tablas que ya existen.

## Garantías

- Orden natural por nombre (`93-…` < `120-…` < `120b-…`).
- Tabla `xplaya_migration` (nombre, checksum SHA-256, fecha). El checksum
  ignora CRLF/LF y BOM.
- Un archivo ya aplicado que cambió **bloquea todo**: un cambio nuevo va en un
  archivo nuevo.
- Un solo migrador a la vez por instancia (`Symfony\Lock`).
- Se detiene en la primera sentencia que falla y no registra ese archivo.

## Lo que no se puede garantizar

MariaDB hace commit implícito en cada DDL: **no hay rollback**. Si un archivo
falla a medias, las sentencias anteriores quedaron aplicadas; el mensaje dice
cuál falló. Se termina a mano y se marca con `--baseline=<archivo>`. Por eso el
comando pregunta si hay respaldo (el comando **no** lo hace solo: necesitaría
las credenciales fuera de la conexión que tiene permitida).

Los `.sql` llevan el prefijo `xplaya_` literal; una instancia con otro prefijo
debe ajustarlos antes de aplicarlos.

Piezas: `Admin/MigrationRunner.php`, `Access/Migration/`,
`Access/Contract/MigrationGatewayInterface.php`,
`Infrastructure/Persistence/PdoMigrationGateway.php`,
`Command/MigrateCommand.php`,
`database/migraciones/128-control-de-migraciones.sql`.
