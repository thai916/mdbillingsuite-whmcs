# Real-UI tests: temporary administrators + PHP built-in server (private ini; Apache and global PHP untouched). Always cleans up.
param([string]$Php = 'D:\Laragon\bin\php\php-8.4.28-Win32-vs17-x64\php.exe', [int]$Port = 8088)
$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot; $root = Split-Path (Split-Path $here -Parent) -Parent
$ini = Join-Path $env:TEMP 'mdbs-php-test.ini'
$txt = Get-Content (Join-Path (Split-Path $Php -Parent) 'php.ini') -Raw
$txt = $txt -replace '(?m)^error_reporting\s*=.*$', 'error_reporting = E_ALL & ~E_DEPRECATED & ~E_STRICT'
$txt = $txt -replace '(?m)^extension_dir\s*=.*$', ('extension_dir = "' + (Join-Path (Split-Path $Php -Parent) 'ext') + '"')
Set-Content $ini $txt -Encoding ascii
$creds = Join-Path $env:TEMP 'mdbs_ui_creds.json'
$env:MDBS_UI_CREDS = $creds; $env:MDBS_PHP = $Php; $env:MDBS_INI = $ini; $env:MDQP_PHP = $Php; $env:MDQP_INI = $ini
$srv = $null; $failed = $true
try {
    & $Php -c $ini (Join-Path $here 'admins.php') setup $creds | Out-Null
    $srv = Start-Process -FilePath $Php -ArgumentList @('-c', $ini, '-S', "127.0.0.1:$Port", '-t', 'D:\Laragon\www\whmcs8') -PassThru -WindowStyle Hidden
    Start-Sleep 2
    & $Php -c $ini (Join-Path $here 'ui01_admin.php')
    $failed = ($LASTEXITCODE -ne 0)
} finally {
    if ($srv) { Stop-Process -Id $srv.Id -Force -ErrorAction SilentlyContinue }
    & $Php -c $ini (Join-Path $here 'admins.php') teardown
    Remove-Item $creds -Force -ErrorAction SilentlyContinue
    # PHP session files created for the temporary administrators (default session.save_path of the private ini)
    $sess = (& $Php -c $ini -r 'echo session_save_path() ?: sys_get_temp_dir();')
    if ($sess -and (Test-Path $sess)) { Get-ChildItem $sess -Filter 'sess_*' -ErrorAction SilentlyContinue | Where-Object { $_.LastWriteTime -gt (Get-Date).AddMinutes(-30) } | ForEach-Object { if ((Get-Content $_.FullName -Raw -ErrorAction SilentlyContinue) -match 'mdbsui_') { Remove-Item $_.FullName -Force -ErrorAction SilentlyContinue } } }
}
if ($failed) { exit 1 } else { exit 0 }