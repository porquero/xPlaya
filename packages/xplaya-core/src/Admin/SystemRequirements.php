<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

/**
 * Revisa que el servidor cumpla lo que xPlaya necesita para funcionar bien:
 * versión de PHP, extensiones, límites de tiempo, memoria y subida de
 * archivos, y carpetas con permiso de escritura. Solo lee el entorno: nunca
 * cambia nada.
 *
 * Cada revisión trae un estado: "ok", "warning" (funciona pero conviene
 * corregirlo) o "error" (algo no va a funcionar). Los textos llevan una clave
 * para que la pantalla los muestre en el idioma activo; el español es el
 * respaldo.
 *
 * @api
 */
final class SystemRequirements
{
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const ERROR = 'error';

    public const MIN_PHP = '8.2.0';
    public const RECOMMENDED_EXECUTION_SECONDS = 180;
    public const RECOMMENDED_MEMORY_BYTES = 256 * 1024 * 1024;
    public const RECOMMENDED_UPLOAD_BYTES = 8 * 1024 * 1024;

    /** Extensión => [qué se pierde sin ella, texto de respaldo]. */
    private const REQUIRED_EXTENSIONS = [
        'pdo_mysql' => 'Conexión a la base de datos MariaDB o MySQL.',
        'mbstring' => 'Manejo de textos con tildes y eñes.',
        'dom' => 'Impresión de registros a PDF.',
        'xml' => 'Lectura de XML y de las plantillas de impresión.',
        'ctype' => 'Validación de textos que usa Symfony.',
        'json' => 'Intercambio de datos con el navegador y la API.',
        'openssl' => 'Cifrado de las claves guardadas (IA y almacenamiento de archivos).',
        'curl' => 'Llamadas a la IA de Setup IA y a servicios externos.',
    ];

    private const RECOMMENDED_EXTENSIONS = [
        'gd' => 'Imágenes dentro de las plantillas de impresión a PDF.',
        'intl' => 'Formatos regionales de números y fechas.',
        'zip' => 'Instalar y actualizar dependencias con Composer.',
        'bcmath' => 'Cálculos decimales exactos.',
        'opcache' => 'Acelera todas las páginas: sin ella cada visita vuelve a leer el código.',
    ];

    /**
     * @param \Closure(string): (string|false) $iniGet
     * @param \Closure(string): bool $extensionLoaded
     * @param \Closure(string): bool $isWritable
     * @param \Closure(string): bool $isDir
     * @param array<int, string> $disabledFunctions
     */
    public function __construct(
        private readonly string $phpVersion,
        private readonly \Closure $iniGet,
        private readonly \Closure $extensionLoaded,
        private readonly \Closure $isWritable,
        private readonly \Closure $isDir,
        private readonly array $disabledFunctions,
        private readonly string $environment,
        private readonly bool $debug,
        private readonly string $projectDir,
    ) {
    }

    /** El verificador sobre el PHP real que está atendiendo la petición. */
    public static function native(string $projectDir, string $environment, bool $debug): self
    {
        $disabled = array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))));

        return new self(
            PHP_VERSION,
            static fn (string $key): string|false => ini_get($key),
            static fn (string $name): bool => extension_loaded($name),
            static fn (string $path): bool => is_writable($path),
            static fn (string $path): bool => is_dir($path),
            array_values($disabled),
            $environment,
            $debug,
            $projectDir,
        );
    }

    /**
     * @return array<int, array{id: string, group: string, title: string, current: string, expected: string, status: string, hint: string}>
     */
    public function checks(): array
    {
        $checks = [$this->phpVersionCheck()];

        foreach (self::REQUIRED_EXTENSIONS as $name => $hint) {
            $checks[] = $this->extensionCheck($name, $hint, self::ERROR);
        }
        foreach (self::RECOMMENDED_EXTENSIONS as $name => $hint) {
            $checks[] = $this->extensionCheck($name, $hint, self::WARNING);
        }

        $checks[] = $this->executionTimeCheck();
        $checks[] = $this->setTimeLimitCheck();
        $checks[] = $this->memoryCheck();
        $checks[] = $this->sizeCheck('upload_max_filesize', 'Tamaño máximo de un archivo subido', 'Campos de tipo Archivo: un archivo más grande que este límite se rechaza antes de llegar a xPlaya.');
        $checks[] = $this->sizeCheck('post_max_size', 'Tamaño máximo de un envío', 'Un formulario más grande que este límite llega vacío. Debe ser igual o mayor que el tamaño máximo de un archivo.');

        foreach (['var/cache' => true, 'var/log' => true, 'var/files' => false] as $relative => $required) {
            $checks[] = $this->folderCheck($relative, $required);
        }

        $checks[] = $this->modeCheck();

        return $checks;
    }

    /**
     * @param array<int, array{status: string}> $checks
     *
     * @return array{ok: int, warning: int, error: int}
     */
    public static function summary(array $checks): array
    {
        $summary = [self::OK => 0, self::WARNING => 0, self::ERROR => 0];
        foreach ($checks as $check) {
            ++$summary[$check['status']];
        }

        return $summary;
    }

    /** "256M", "1G", "512K", "-1" o bytes planos => bytes (-1 = sin límite). */
    public static function toBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 * 1024 * 1024,
            'M' => $number * 1024 * 1024,
            'K' => $number * 1024,
            default => $number,
        };
    }

    /** @return array<string, string> */
    private function check(string $id, string $group, string $title, string $current, string $expected, string $status, string $hint): array
    {
        return ['id' => $id, 'group' => $group, 'title' => $title, 'current' => $current, 'expected' => $expected, 'status' => $status, 'hint' => $hint];
    }

    /** @return array<string, string> */
    private function phpVersionCheck(): array
    {
        $ok = version_compare($this->phpVersion, self::MIN_PHP, '>=');

        return $this->check('phpVersion', 'php', 'Versión de PHP', $this->phpVersion, '≥ 8.2', $ok ? self::OK : self::ERROR, 'xPlaya necesita PHP 8.2 o superior. Pide el cambio de versión a tu proveedor de hosting.');
    }

    /** @return array<string, string> */
    private function extensionCheck(string $name, string $hint, string $failStatus): array
    {
        $loaded = ($this->extensionLoaded)($name);

        return $this->check('ext_' . $name, 'extensions', $name, $loaded ? 'Instalada' : 'Falta', 'Instalada', $loaded ? self::OK : $failStatus, $hint);
    }

    /** @return array<string, string> */
    private function executionTimeCheck(): array
    {
        $seconds = (int) (($this->iniGet)('max_execution_time') ?: 0);
        $ok = $seconds === 0 || $seconds >= self::RECOMMENDED_EXECUTION_SECONDS;
        $current = $seconds === 0 ? 'Sin límite' : $seconds . ' s';

        return $this->check(
            'maxExecutionTime',
            'limits',
            'Tiempo máximo de ejecución',
            $current,
            '≥ ' . self::RECOMMENDED_EXECUTION_SECONDS . ' s',
            $ok ? self::OK : self::WARNING,
            'Setup IA puede tardar uno o dos minutos en responder. Con un límite menor el servidor corta la solicitud y la pantalla falla. Súbelo (max_execution_time) en la configuración de PHP o pídeselo a tu proveedor.',
        );
    }

    /** @return array<string, string> */
    private function setTimeLimitCheck(): array
    {
        $disabled = in_array('set_time_limit', $this->disabledFunctions, true);

        return $this->check(
            'setTimeLimit',
            'limits',
            'Ampliar el tiempo por petición',
            $disabled ? 'Desactivado por el servidor' : 'Permitido',
            'Permitido',
            $disabled ? self::WARNING : self::OK,
            'xPlaya pide más tiempo por su cuenta para las tareas largas (como Setup IA). Si el servidor desactiva set_time_limit no puede, y manda el límite general de arriba.',
        );
    }

    /** @return array<string, string> */
    private function memoryCheck(): array
    {
        $raw = (string) (($this->iniGet)('memory_limit') ?: '');
        $bytes = self::toBytes($raw);
        $ok = $bytes === -1 || $bytes >= self::RECOMMENDED_MEMORY_BYTES;

        return $this->check('memoryLimit', 'limits', 'Memoria por petición', $bytes === -1 ? 'Sin límite' : $raw, '≥ 256M', $ok ? self::OK : self::WARNING, 'Generar PDF, exportar listados grandes y ejecutar planes de Setup IA consumen memoria. Con menos de 256M pueden fallar con registros o documentos grandes (memory_limit).');
    }

    /** @return array<string, string> */
    private function sizeCheck(string $ini, string $title, string $hint): array
    {
        $raw = (string) (($this->iniGet)($ini) ?: '');
        $bytes = self::toBytes($raw);
        $ok = $bytes === -1 || $bytes >= self::RECOMMENDED_UPLOAD_BYTES;

        return $this->check($ini, 'limits', $title, $bytes === -1 ? 'Sin límite' : $raw, '≥ 8M', $ok ? self::OK : self::WARNING, $hint);
    }

    /** @return array<string, string> */
    private function folderCheck(string $relative, bool $required): array
    {
        $path = $this->projectDir . '/' . $relative;
        $exists = ($this->isDir)($path);
        // Una carpeta que aún no existe se puede crear si su carpeta madre admite escritura.
        $writable = $exists ? ($this->isWritable)($path) : ($this->isWritable)(dirname($path));
        $hint = match ($relative) {
            'var/cache' => 'Plantillas y catálogo compilados, y archivos temporales de impresión. El usuario del servidor web debe poder escribir aquí.',
            'var/log' => 'Registro de errores del sistema. El usuario del servidor web debe poder escribir aquí.',
            default => 'Archivos subidos cuando el almacenamiento es "Carpeta del servidor". Se crea sola si la carpeta madre admite escritura.',
        };

        return $this->check('folder_' . str_replace('/', '_', $relative), 'folders', $relative, $writable ? 'Con permiso de escritura' : 'Sin permiso de escritura', 'Con permiso de escritura', $writable ? self::OK : ($required ? self::ERROR : self::WARNING), $hint);
    }

    /** @return array<string, string> */
    private function modeCheck(): array
    {
        $production = $this->environment === 'prod';
        $current = $this->environment . ($this->debug ? ' + debug' : '');

        return $this->check(
            'mode',
            'mode',
            'Modo de ejecución',
            $current,
            $production ? 'prod' : 'dev',
            $production && $this->debug ? self::WARNING : self::OK,
            'En un sitio real usa APP_ENV=prod y APP_DEBUG=0: la depuración muestra detalles internos y vuelve lento el sistema.',
        );
    }
}
