# Runs every test tier and prints a results table. Tiers are reported SEPARATELY (see docs/TEST-RESULTS.md).
#   powershell -File tests\run-all.ps1 [-FromZip] [-SkipUi]
# Local WHMCS only. Never contacts Razorpay or production. Apache and the global php.ini are not touched (private ini).
param([switch]$FromZip, [switch]$SkipUi)
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$php84 = 'D:\Laragon\bin\php\php-8.4.28-Win32-vs17-x64\php.exe'
$php81 = 'D:\Laragon\bin\php\php-8.1.10-Win32-vs16-x64\php.exe'
$ini = Join-Path $env:TEMP 'mdbs-php-test.ini'
$txt = Get-Content (Join-Path (Split-Path $php84 -Parent) 'php.ini') -Raw
$txt = $txt -replace '(?m)^error_reporting\s*=.*$', 'error_reporting = E_ALL & ~E_DEPRECATED & ~E_STRICT'
$txt = $txt -replace '(?m)^extension_dir\s*=.*$', ('extension_dir = "' + (Join-Path (Split-Path $php84 -Parent) 'ext') + '"')
Set-Content $ini $txt -Encoding ascii
$env:MDBS_PHP = $php84; $env:MDBS_INI = $ini; $env:MDQP_PHP = $php84; $env:MDQP_INI = $ini
$rows = New-Object System.Collections.ArrayList
$logDir = Join-Path (Split-Path $PSScriptRoot -Parent) 'docs\logs\raw'
New-Item -ItemType Directory -Force $logDir | Out-Null
function Add-Row($tier, $name, $php, $out) {
    $leaf = (($tier + '_' + $name + '_' + $php) -replace '[^A-Za-z0-9._-]', '_') + '.txt'
    ($out | Out-String) | Set-Content (Join-Path $logDir $leaf) -Encoding utf8
    foreach ($f in ($out | Select-String -Pattern '^\s*(FAIL|\s+FAIL)\b|^\s+FAIL ')) { Write-Host ("  !! [$name] " + $f.Line.Trim()) }
    $line = ($out | Select-String -Pattern '(passed:\s*\d+\s+failed:\s*\d+|Tests:\s*\d+, passed:\s*\d+, failed:\s*\d+|scanned \d+ PHP files; problems: \d+|No syntax errors)' | Select-Object -Last 1)
    $txt = if ($line) { $line.Line.Trim() } else { 'NO RESULT LINE' }
    [void]$rows.Add([pscustomobject]@{ Tier = $tier; Suite = $name; PHP = $php; Result = $txt })
}
# 1. syntax
foreach ($p in @(@('8.1.10', $php81), @('8.4.28', $php84))) {
    $bad = 0; $n = 0
    Get-ChildItem (Join-Path $root 'modules\addons\mdbillingsuite_whmcs'), (Join-Path $root 'tests'), (Join-Path $root 'tools') -Recurse -Filter *.php | ForEach-Object { $n++; $o = & $p[1] -l $_.FullName 2>&1; if ($LASTEXITCODE -ne 0) { $bad++; Write-Host $o } }
    [void]$rows.Add([pscustomobject]@{ Tier = 'syntax'; Suite = "php -l ($n files)"; PHP = $p[0]; Result = "errors: $bad" })
}
# 2. static scan
Add-Row 'static' 'static_check (7.4 floor, heuristic)' '8.4.28' (& $php84 -c $ini (Join-Path $PSScriptRoot 'suite\static_check.php') 2>&1)
# 3. unit + mocked API
foreach ($p in @(@('8.1.10', $php81), @('8.4.28', $php84))) {
    Add-Row 'unit' 'Pause Reminders (fake store/gateway)' $p[0] (& $p[1] (Join-Path $PSScriptRoot 'pause_reminders\run.php') 2>&1)
    Add-Row 'unit+mocked-API' 'Quick Pay (pure + mocked Razorpay transport)' $p[0] (& $p[1] (Join-Path $PSScriptRoot 'quick_pay\unit\run.php') 2>&1)
}
# 4. WHMCS runtime (real WHMCS 8.13.1 + MySQL; mocked Razorpay where payments are involved)
if ($FromZip) {
    $zip = Get-ChildItem (Join-Path $root 'dist') -Filter 'mdbillingsuite_whmcs-*-development-preview.zip' | Sort-Object LastWriteTime | Select-Object -Last 1
    if (-not $zip) { throw 'no ZIP in dist/ - run tools/build.php first' }
    $tmp = Join-Path $env:TEMP 'mdbs_zip_install'
    if (Test-Path $tmp) { Remove-Item $tmp -Recurse -Force }
    New-Item -ItemType Directory $tmp | Out-Null
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [IO.Compression.ZipFile]::ExtractToDirectory($zip.FullName, $tmp)
    robocopy (Join-Path $tmp 'modules\addons\mdbillingsuite_whmcs') 'D:\Laragon\www\whmcs8\modules\addons\mdbillingsuite_whmcs' /MIR /NFL /NDL /NJH /NJS /NP | Out-Null
    $tier = 'ZIP-install (same suites, installed from the ZIP)'
} else {
    & powershell -NoProfile -File (Join-Path $root 'tools\deploy-local.ps1') | Out-Null
    $tier = 'WHMCS-runtime'
}
& $php84 -c $ini (Join-Path $PSScriptRoot 'quick_pay\runtime\setup_activate.php') | Out-Null
$suites = @(
    'quick_pay\runtime\r01_lifecycle', 'quick_pay\runtime\r02_email_tokens', 'quick_pay\runtime\r03_links', 'quick_pay\runtime\r04_payments', 'quick_pay\runtime\r05_http',
    'quick_pay\runtime\r06_admin', 'quick_pay\runtime\r07_rollback', 'quick_pay\runtime\r08_coexistence',
    'pause_reminders\runtime\p01_hosting', 'pause_reminders\runtime\p02_concurrency', 'suite\s01_integration', 'suite\s02_migration')
foreach ($s in $suites) {
    & $php84 -c $ini (Join-Path $PSScriptRoot 'quick_pay\runtime\setup_activate.php') | Out-Null   # WHMCS reads its cached hook list at boot
    Add-Row $tier $s '8.4.28' (& $php84 -c $ini (Join-Path $PSScriptRoot "$s.php") 2>&1)
}
# 5. real admin UI
if (-not $SkipUi) {
    $o = & powershell -NoProfile -File (Join-Path $PSScriptRoot 'ui\run-ui.ps1') 2>&1
    Add-Row 'WHMCS-admin-UI (real HTTP login, temporary admins)' 'ui01_admin' '8.4.28' $o
}
$rows | Format-Table -AutoSize -Wrap | Out-String -Width 220