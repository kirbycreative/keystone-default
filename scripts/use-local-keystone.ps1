param([Parameter(Mandatory = $true)][string]$Path, [string]$ProjectRoot = (Split-Path $PSScriptRoot -Parent))
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath $ProjectRoot).Path
$source = (Resolve-Path -LiteralPath $Path).Path
$package = Get-Content -LiteralPath (Join-Path $source 'composer.json') -Raw | ConvertFrom-Json
if ($package.name -ne 'keystone/admin') { throw 'Path must point to the keystone/admin package.' }
$manifest = Get-Content -LiteralPath (Join-Path $root 'composer.json') -Raw | ConvertFrom-Json
$lock = Get-Content -LiteralPath (Join-Path $root 'composer.lock') -Raw | ConvertFrom-Json
$version = ($lock.packages | Where-Object name -eq 'keystone/admin').version
if (!$version) { throw 'keystone/admin must exist in composer.lock.' }
$manifest.repositories = @(@{ type = 'path'; url = $source.Replace('\', '/'); options = @{ symlink = $true; versions = @{ 'keystone/admin' = $version } } }) + @($manifest.repositories)
$utf8 = [Text.UTF8Encoding]::new($false)
[IO.File]::WriteAllText((Join-Path $root 'composer.local.json'), ($manifest | ConvertTo-Json -Depth 50), $utf8)
if (!(Test-Path -LiteralPath (Join-Path $root 'composer.local.lock'))) {
    Copy-Item -LiteralPath (Join-Path $root 'composer.lock') -Destination (Join-Path $root 'composer.local.lock')
}
# Preserve local vendor edits before Composer replaces the independent checkout.
$installed = Join-Path $root 'vendor/keystone/admin'
if ((Test-Path -LiteralPath $installed) -and !((Get-Item -LiteralPath $installed).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
    $backup = Join-Path $root ('storage/app/keystone-backup-' + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path (Split-Path $backup -Parent) -Force | Out-Null
    Move-Item -LiteralPath $installed -Destination $backup -Force
    Write-Host "Preserved previous checkout: $backup"
}
$previousComposer = $env:COMPOSER
$env:COMPOSER = 'composer.local.json'
Push-Location $root
try {
    & composer update keystone/admin --no-interaction --no-scripts --no-audit
    if ($LASTEXITCODE -ne 0) { throw 'Local Keystone installation failed; the previous checkout is preserved in storage/app.' }
    & php artisan package:discover --ansi
    if ($LASTEXITCODE -ne 0) { throw 'Laravel package discovery failed.' }
    & php artisan view:clear
    if ($LASTEXITCODE -ne 0) { throw 'View cache clearing failed.' }
} finally {
    $env:COMPOSER = $previousComposer
    Pop-Location
}