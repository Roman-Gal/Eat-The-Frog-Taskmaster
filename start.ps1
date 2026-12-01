$ErrorActionPreference = 'Stop'
Push-Location -LiteralPath $PSScriptRoot
try {
    if (-not (Test-Path -LiteralPath 'vendor/autoload.php')) { throw 'Спочатку виконайте composer install.' }
    & php bin/console app:migrate
    if ($LASTEXITCODE -ne 0) { throw 'Не вдалося застосувати міграції.' }
    Write-Host 'Планер: http://127.0.0.1:8098 (Ctrl+C для зупинки)'
    & php -S 127.0.0.1:8098 -t public router.php
} finally {
    Pop-Location
}
