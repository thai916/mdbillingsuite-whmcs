# Replaces the entry points of a standalone legacy addon with retirement stubs (idempotent).
# Run ONLY after the legacy addon has been deactivated and a backup exists. Rollback: tools\restore-legacy.ps1.
param([Parameter(Mandatory)][ValidateSet('md_quickpay','pause_reminders','md_billing_suite')][string]$Module, [string]$Whmcs = 'D:\Laragon\www\whmcs8', [Parameter(Mandatory)][string]$BackupDir)
$dst = Join-Path $Whmcs "modules\addons\$Module"
if (-not (Test-Path $dst)) { Write-Host "Nothing to retire: $dst does not exist"; exit 0 }
$bk = Join-Path $BackupDir "files_$Module"
if (-not (Test-Path $bk)) { throw "No file backup at $bk - refusing to retire" }
$stubs = Join-Path $PSScriptRoot "legacy-retire\$Module"
Copy-Item (Join-Path $stubs '*') $dst -Force
Write-Host "Retired $Module (stubs copied over entry points; originals in $bk)"