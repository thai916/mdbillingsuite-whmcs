# Runs the WHMCS-runtime suites against the LOCAL WHMCS (real WHMCS + MySQL, mocked Razorpay).
# Never touches the official gateway, never talks to Razorpay.
param(
    [string]$Php = 'D:\Laragon\bin\php\php-8.4.28-Win32-vs17-x64\php.exe',
    [string[]]$Suites = @('r01_lifecycle', 'r02_email_tokens', 'r03_links', 'r04_payments', 'r05_http', 'r06_admin', 'r07_rollback'),
    [switch]$StrictErrors,  # E_ALL: surfaces any notice/warning/deprecation (WHMCS 8.13's own PHP 8.4 deprecations will be noisy)
    [switch]$FromZip        # install the built dist ZIP (extracted to a clean temp dir) instead of the source tree
)
$ErrorActionPreference = 'Stop'
$Suites = @($Suites | ForEach-Object { $_ -split ',' })   # `powershell -File` passes "a,b" as one string
$root = Split-Path (Split-Path $PSScriptRoot -Parent) -Parent
if ($FromZip) {
    $zip = Get-ChildItem (Join-Path $root 'dist') -Filter 'mdbillingsuite_whmcs-*-development-preview.zip' | Sort-Object LastWriteTime | Select-Object -Last 1
    if (-not $zip) { throw 'no ZIP in dist/ - run tools/build.php first' }
    $tmp = Join-Path $env:TEMP 'mdbs_zip_install'
    if (Test-Path $tmp) { Remove-Item $tmp -Recurse -Force }
    New-Item -ItemType Directory $tmp | Out-Null
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [IO.Compression.ZipFile]::ExtractToDirectory($zip.FullName, $tmp)
    Write-Host "Installing from $($zip.Name)"
    $dst = 'D:\Laragon\www\whmcs8\modules\addons\mdbillingsuite_whmcs'
    robocopy (Join-Path $tmp 'modules\addons\mdbillingsuite_whmcs') $dst /MIR /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "robocopy failed ($LASTEXITCODE)" }
} else {
    & powershell -File (Join-Path $root 'tools\deploy-local.ps1') | Out-Null
}

# WHMCS 8.13 emits PHP 8.4 deprecations; use a private ini (CLI + built-in server only, Apache untouched).
$ini = Join-Path $env:TEMP 'mdbs-php-test.ini'
$txt = Get-Content (Join-Path (Split-Path $Php -Parent) 'php.ini') -Raw
$level = if ($StrictErrors) { 'E_ALL' } else { 'E_ALL & ~E_DEPRECATED & ~E_STRICT' }
$txt = $txt -replace '(?m)^error_reporting\s*=.*$', "error_reporting = $level"
$txt = $txt -replace '(?m)^extension_dir\s*=.*$', ('extension_dir = "' + (Join-Path (Split-Path $Php -Parent) 'ext') + '"')
Set-Content $ini $txt -Encoding ascii

$env:MDQP_PHP = $Php
$env:MDQP_INI = $ini
$failed = @()
foreach ($s in $Suites) {
    $file = Join-Path $PSScriptRoot "runtime\$s.php"
    if (-not (Test-Path $file)) { Write-Host "skip $s (not present)"; continue }
    # WHMCS reads its cached addon/hook list at boot, so (re)activate in a separate process first.
    & $Php -c $ini (Join-Path $PSScriptRoot 'runtime\setup_activate.php') | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'addon activation pre-flight failed' }
    Write-Host "`n################ $s"
    & $Php -c $ini $file
    if ($LASTEXITCODE -ne 0) { $failed += $s }
}
Write-Host "`n================ runtime suites failed: $($failed.Count)"
$failed | ForEach-Object { Write-Host "  - $_" }
exit $failed.Count
