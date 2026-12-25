<#
.SYNOPSIS
    Comprime backend/, packages/ y database/ en un zip listo para subir al servidor.

.DESCRIPTION
    Deja fuera lo que no debe viajar: cache y logs (backend/var), archivos .env
    (cada servidor tiene los suyos), carpetas vendor, caches de herramientas,
    el control de versiones y las pruebas. Con las opciones se puede volver a
    incluir vendor o las pruebas.

    Instalacion nueva: subir, descomprimir y abrir la direccion en el navegador
    (asistente de instalacion). El zip lleva backend/.env como .env.dist, asi no
    pisa el .env de un servidor que ya existe.

    Para actualizar una instancia:
        composer install --no-dev --optimize-autoloader   (si no se subio vendor)
        php bin/console cache:clear --env=prod
        aplicar los database/migraciones/*.sql nuevos

.PARAMETER Salida
    Ruta del zip. Por defecto dist/xplaya-AAAAMMDD-HHmm.zip dentro del proyecto.

.PARAMETER IncluirVendor
    Incluye backend/vendor y packages/*/vendor (pesan mucho; solo si el servidor no puede correr composer).

.PARAMETER IncluirPruebas
    Incluye la carpeta tests y phpunit.xml.dist.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts/empaquetar.ps1
#>
param(
    [string]$Salida,
    [switch]$IncluirVendor,
    [switch]$IncluirPruebas
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$raiz = Split-Path -Parent $PSScriptRoot
if (-not $Salida) {
    $dist = Join-Path $raiz 'dist'
    New-Item -ItemType Directory -Force -Path $dist | Out-Null
    $Salida = Join-Path $dist ('xplaya-' + (Get-Date -Format 'yyyyMMdd-HHmm') + '.zip')
}
$Salida = [System.IO.Path]::GetFullPath($Salida)
if (Test-Path $Salida) { Remove-Item $Salida -Force }

# Carpetas que se omiten en cualquier nivel (por nombre).
$carpetasOmitidas = @('.git', '.idea', '.vscode', 'node_modules', '.phpunit.cache')
# Carpetas que se omiten solo en una ruta relativa exacta.
$rutasOmitidas = @('backend/var', 'backend/public/bundles', 'backend/config/installed.lock')
if (-not $IncluirVendor) { $carpetasOmitidas += 'vendor' }
if (-not $IncluirPruebas) { $rutasOmitidas += @('backend/tests', 'packages/xplaya-core/tests') }

function Debe-Omitir([string]$relativa, [bool]$esCarpeta) {
    $partes = $relativa.Split('/')
    $nombre = $partes[-1]
    if ($esCarpeta) {
        if ($rutasOmitidas -contains $relativa) { return $true }
        # vendor de AssetMapper (backend/assets/vendor) SI viaja: el servidor no lo descarga solo.
        if ($nombre -eq 'vendor' -and $relativa -eq 'backend/assets/vendor') { return $false }
        return $carpetasOmitidas -contains $nombre
    }
    if ($nombre -like '.env*' -and $nombre -ne '.env.dist') { return $true }
    if ($nombre -like '*.cache' -or $nombre -eq '.php-cs-fixer.cache') { return $true }
    if ($nombre -in @('Thumbs.db', '.DS_Store', 'composer.lock') -and $relativa -like 'packages/*') { return $true }
    if (-not $IncluirPruebas -and $nombre -in @('phpunit.xml.dist', 'phpstan.neon')) { return $true }
    return $false
}

$fs = [System.IO.File]::Open($Salida, [System.IO.FileMode]::CreateNew)
$zip = New-Object System.IO.Compression.ZipArchive($fs, [System.IO.Compression.ZipArchiveMode]::Create)
$archivos = 0
$bytes = 0

function Agregar([string]$carpeta, [string]$relativa) {
    foreach ($entrada in Get-ChildItem -LiteralPath $carpeta -Force) {
        $rel = "$relativa/$($entrada.Name)"
        if ($entrada.PSIsContainer) {
            if (Debe-Omitir $rel $true) { continue }
            Agregar $entrada.FullName $rel
        } else {
            if ($rutasOmitidas -contains $rel -or (Debe-Omitir $rel $false)) { continue }
            [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $entrada.FullName, $rel, [System.IO.Compression.CompressionLevel]::Optimal)
            $script:archivos++
            $script:bytes += $entrada.Length
        }
    }
}

try {
    foreach ($base in @('backend', 'packages', 'database')) {
        Agregar (Join-Path $raiz $base) $base
    }
    # Valores base sin secretos, que Symfony usa solo si el servidor no tiene su .env.
    [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, (Join-Path $raiz 'backend/.env'), 'backend/.env.dist', [System.IO.Compression.CompressionLevel]::Optimal)
    $script:archivos++
} finally {
    $zip.Dispose()
    $fs.Dispose()
}

$tamano = [math]::Round((Get-Item $Salida).Length / 1MB, 2)
Write-Host "Listo: $Salida"
Write-Host "$archivos archivos, $tamano MB comprimidos."
if (-not $IncluirVendor) {
    Write-Host 'Sin vendor: en el servidor corre "composer install --no-dev --optimize-autoloader".'
}
