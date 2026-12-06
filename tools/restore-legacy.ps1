# ROLLBACK: restores a legacy addon's original files from a backup directory. Run only after MD Billing Suite
# has been deactivated (it refuses while obligations exist), then activate the legacy addon again.
param([Parameter(Mandatory)][ValidateSet('md_quickpay','pause_reminders','md_billing_suite')][string]$Module, [string]$Whmcs = 'D:\Laragon\www\whmcs8', [Parameter(Mandatory)][string]$BackupDir)
$bk = Join-Path $BackupDir "files_$Module"
if (-not (Test-Path $bk)) { throw "No file backup at $bk" }
robocopy $bk (Join-Path $Whmcs "modules\addons\$Module") /MIR /NFL /NDL /NJH /NJS /NP | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy failed ($LASTEXITCODE)" }
Write-Host "Restored $Module from $bk. Now deactivate MD Billing Suite (if active) and activate $Module in Setup > Addon Modules."