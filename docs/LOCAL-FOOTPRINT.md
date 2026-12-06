# Local WHMCS footprint report (D:\Laragon\www\whmcs8, WHMCS 8.13.1)

State at the end of the session (2026-12-06, ~20:40). Nothing outside the items below was modified; WHMCS core files were not touched (a scan of files modified during the work found only the paths listed here).

## Files
| Path | Change |
|---|---|
| `modules/addons/md_billing_suite/` | **added** — 88 files, byte-identical to `dist/md_billing_suite-0.1.0-development-preview.zip` (verified by hash comparison) |
| `modules/addons/md_quickpay/` | `hooks.php`, `md_quickpay.php`, `pay.php`, `webhook.php`, `index.php` **replaced by retirement stubs** (marker `MDBS_RETIRED`); every other legacy file left in place. Originals are in `D:\Laragon\backups\md_billing_suite\20261206-193549\files_md_quickpay`; rollback = `tools\restore-legacy.ps1`. |
| `modules/servers/mdbstest/` | created and removed by every PR runtime run — **absent now** |
| `includes/hooks/mdbs_probe_tmp.php` | diagnostic probe, removed — **absent now** |
| templates cache | WHMCS regenerated its own compiled templates (expected) |

## Database
* **New tables:** `mod_md_bsuite_kv` (4 rows: installed/schema version + two feature states, both `disabled`), `mod_md_pause_reminders`, `mod_md_pause_reminder_services`, `mod_md_pause_service_state`, `mod_md_pause_reminder_logs` (all empty). Existing `mod_md_quickpay_*` unchanged in structure (links/payments/tokens/hits empty; kv = the same three rows).
* **Secrets:** `token_secret` never changed (SHA-256 of the plaintext identical before and after, so every issued URL token remains valid). `webhook_secret` was rotated by the ported admin test `r06` and then **restored from the backup** (fingerprint identical to the original). Neither value is recorded anywhere.
* `tbladdonmodules`: `md_quickpay` rows removed by its deactivation (as WHMCS does); `md_billing_suite` has only `version` (no `access` row: **no administrator role currently has access to the addon page** — grant it under *Setup ▸ Addon Modules ▸ Configure ▸ Access Control* before using the UI). Settings `ActiveAddonModules` / `AddonModulesHooks` = `md_billing_suite`.
* `tblconfiguration` `AutoTermination`/`AutoTerminationDays` were toggled inside one test and restored (`''` / `30`).
* Test data: every client, product, product group, service, invoice, order, transaction and the temporary INR currency created by tests was removed (all counts 0 / currency count 1 as before). Temporary administrators, roles, permissions and admin-log rows: removed; no PHP session files mention them.
* **Activity Log:** not deleted. `MD Quick Pay:` ≈1,012 lines (558 before this session), `MD Pause Reminders:` ≈712, `MD Billing Suite:` ≈60 — all dated 2026-12-06 from test runs; the administrator may delete them.
* No email was sent (`tblemails` = 0).

## Processes
The PHP built-in test servers were stopped after each run; no Apache/global PHP configuration was changed.