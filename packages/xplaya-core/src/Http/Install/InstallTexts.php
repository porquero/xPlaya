<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Install;

/**
 * The installer's own texts: before installing there is no database to read
 * labels from.
 */
final class InstallTexts
{
    public function __construct(public readonly string $locale)
    {
    }

    public function get(string $key, string ...$values): string
    {
        $pair = self::TEXTS[$key] ?? [$key, $key];
        $text = $pair[$this->locale === 'en_US' ? 1 : 0];

        return $values === [] ? $text : vsprintf($text, $values);
    }

    /** The requirement checker writes in Spanish; this is its English side. */
    public function requirement(string $spanish): string
    {
        return $this->locale === 'en_US' ? (self::REQUIREMENTS[$spanish] ?? $spanish) : $spanish;
    }

    private const TEXTS = [
        'title' => ['Instalación de xPlaya', 'xPlaya installation'],
        'step' => ['Paso %s de %s', 'Step %s of %s'],
        'next' => ['Continuar', 'Continue'],
        'back' => ['Volver', 'Back'],
        'install' => ['Instalar', 'Install'],

        'step.key' => ['Clave de instalación', 'Installation key'],
        'step.requirements' => ['Requisitos del servidor', 'Server requirements'],
        'step.database' => ['Base de datos', 'Database'],
        'step.admin' => ['Primer administrador', 'First administrator'],
        'step.regional' => ['Región y moneda', 'Region and currency'],
        'step.mail' => ['Correo (opcional)', 'Email (optional)'],
        'step.confirm' => ['Confirmar', 'Confirm'],

        'key.text' => ['Para comprobar que tienes acceso al servidor, abre este archivo y copia su contenido:', 'To confirm you have access to the server, open this file and copy its content:'],
        'key.label' => ['Clave', 'Key'],
        'key.wrong' => ['La clave no coincide.', 'The key does not match.'],

        'req.ok' => ['Correcto', 'OK'],
        'req.warning' => ['Aviso', 'Warning'],
        'req.error' => ['Falta', 'Missing'],
        'req.blocked' => ['Corrige lo marcado como "Falta" y vuelve a cargar esta página.', 'Fix what is marked "Missing" and reload this page.'],
        'req.writable' => ['Carpeta con permiso de escritura: %s', 'Writable folder: %s'],
        'req.assets' => ['Archivos de la interfaz (bin/console importmap:install)', 'Interface files (bin/console importmap:install)'],
        'req.sql' => ['Archivos de la carpeta database/', 'Files of the database/ folder'],

        'db.text' => ['La base de datos ya tiene que existir, sin tablas de xPlaya (por ejemplo, creada desde cPanel).', 'The database must already exist, without xPlaya tables (for example, created from cPanel).'],
        'dbHost' => ['Servidor', 'Host'],
        'dbPort' => ['Puerto', 'Port'],
        'dbName' => ['Nombre de la base', 'Database name'],
        'dbUser' => ['Usuario', 'User'],
        'dbPassword' => ['Contraseña', 'Password'],

        'adminName' => ['Nombre', 'Name'],
        'adminEmail' => ['Correo', 'Email'],
        'adminPassword' => ['Contraseña (8 caracteres o más)', 'Password (8 characters or more)'],
        'adminPasswordRepeat' => ['Repite la contraseña', 'Repeat the password'],

        'timeZone' => ['Zona horaria', 'Time zone'],
        'locale' => ['Idioma', 'Language'],
        'dateFormat' => ['Formato de fecha', 'Date format'],
        'timeFormat' => ['Formato de hora', 'Time format'],
        'currencyCode' => ['Código de la moneda base (3 letras)', 'Base currency code (3 letters)'],
        'currencyName' => ['Nombre de la moneda', 'Currency name'],
        'currencySymbol' => ['Símbolo', 'Symbol'],

        'mail.text' => ['Sirve para enviar avisos. Puedes dejarlo vacío y completarlo después en .env.local.', 'Used to send notifications. You can leave it empty and fill it in later in .env.local.'],
        'appUrl' => ['Dirección pública de esta instalación', 'Public address of this installation'],
        'mailerDsn' => ['Servidor de correo (smtp://usuario:clave@servidor:587)', 'Mail server (smtp://user:password@server:587)'],
        'mailFrom' => ['Remitente', 'Sender'],

        'confirm.text' => ['Revisa los datos. La instalación se hace una sola vez.', 'Check the data. The installation runs only once.'],

        'error.required' => ['Completa este campo.', 'Fill in this field.'],
        'error.invalid' => ['El valor no es válido.', 'The value is not valid.'],
        'error.password_length' => ['La contraseña debe tener entre 8 y 72 caracteres.', 'The password must be 8 to 72 characters long.'],
        'error.password_repeat' => ['Las contraseñas no coinciden.', 'The passwords do not match.'],
        'error.connection' => ['No fue posible conectar con la base de datos.', 'Could not connect to the database.'],
        'error.server_version' => ['Se necesita MariaDB 10.6 o MySQL 8 como mínimo.', 'MariaDB 10.6 or MySQL 8 is required at least.'],
        'error.database_not_empty' => ['La base ya tiene tablas de xPlaya. Usa una base sin ellas.', 'The database already has xPlaya tables. Use one without them.'],
        'error.privileges' => ['El usuario no puede crear tablas en esa base.', 'The user cannot create tables in that database.'],
        'error.installed' => ['Esta instancia ya está instalada.', 'This instance is already installed.'],
        'error.running' => ['Hay otra instalación en curso. Espera un momento.', 'Another installation is in progress. Wait a moment.'],
        'error.not_writable' => ['No se puede escribir en el servidor.', 'Could not write on the server.'],
        'error.missing_file' => ['Falta un archivo de la instalación.', 'An installation file is missing.'],
        'error.fields' => ['Hay datos por corregir.', 'Some data needs to be corrected.'],
        'error.failed' => ['La instalación falló. No quedó nada creado: puedes volver a intentarlo.', 'The installation failed. Nothing was left created: you can try again.'],
        'error.expired' => ['La sesión venció. Vuelve a empezar.', 'The session expired. Start again.'],

        'done.title' => ['xPlaya quedó instalado', 'xPlaya is installed'],
        'done.cron' => ['Programa estas tareas (cron) en el servidor:', 'Schedule these tasks (cron) on the server:'],
        'done.pending' => ['Esto no se pudo hacer solo. Ejecútalo en el servidor, dentro de backend/:', 'This could not be done automatically. Run it on the server, inside backend/:'],
        'done.marker' => ['No se pudo crear config/installed.lock: créalo a mano (vacío).', 'config/installed.lock could not be created: create it by hand (empty).'],
        'done.login' => ['Iniciar sesión', 'Sign in'],
    ];

    private const REQUIREMENTS = [
        'Versión de PHP' => 'PHP version',
        'Tiempo máximo de ejecución' => 'Maximum execution time',
        'Ampliar el tiempo por petición' => 'Extending the time per request',
        'Memoria por petición' => 'Memory per request',
        'Tamaño máximo de un archivo subido' => 'Maximum size of an uploaded file',
        'Tamaño máximo de un envío' => 'Maximum size of a submission',
        'Modo de ejecución' => 'Running mode',
        'Instalada' => 'Installed',
        'Falta' => 'Missing',
        'Sin límite' => 'No limit',
        'Permitido' => 'Allowed',
        'Desactivado por el servidor' => 'Disabled by the server',
    ];
}
