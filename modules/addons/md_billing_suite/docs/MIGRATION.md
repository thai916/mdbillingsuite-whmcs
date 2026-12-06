# Migration from the standalone addons

The standalone **MD Quick Pay** (`md_quickpay`) and **MD Pause Reminders** (`pause_reminders`) share their table names with the suite on purpose: **no data is copied or renamed**. Migration = *retire the old code, activate the suite*. Two code bases must never process the same records, so ownership is enforced three ways: (1) the suite refuses to activate/enable a feature while the matching standalone addon is active; (2) retirement stubs replace the old entry points; (3) both use the same invoice lock names.

## Settings and secrets
* Quick Pay's **token signing secret and webhook secret stay in `mod_md_quickpay_kv`** (WHMCS-encrypted) — they are never regenerated, so issued payment URLs and the Razorpay webhook secret stay valid. Verify with a fingerprint (docs/TEST-RESULTS.md shows how it was done locally).
* Standalone **addon-field settings** (`tbladdonmodules`, e.g. `enabled`, `expiry_days`, `allow_test_keys`, `enable_hosting_protection`) live under the old module id and are **not copied automatically**; re-enter them under the suite (the old `enabled` becomes the feature state). WHMCS deletes them anyway when the old addon is deactivated.
* The standalone `access` role list is per module: grant roles again under *Access Control* for `md_billing_suite`.

## Public URLs and webhooks (read before cutting over)
* Payment URLs have the form `…/modules/addons/<module>/pay.php?token=…`. The token stays valid but **the path changes** to `md_billing_suite`. The retired `md_quickpay/pay.php` answers **410 Gone**. If any URL was already sent to customers, or a Razorpay webhook already points at `…/md_quickpay/webhook.php`, you must either regenerate/send new links, update the webhook URL, **or** keep a forwarding shim (not shipped; ask for the smallest one: a 4-line `require` of the suite's `pay.php`/`webhook.php` in the old directory).
* **Local environment (verified 2026-12-06):** the legacy tables held no tokens, links, payments or hits and the webhook was never configured, so no shim was installed.

## Procedure (per installation)
1. **Back up** files and the tables `mod_md_quickpay_*`, `mod_md_pause_*`, `tbladdonmodules`, relevant `tblconfiguration` rows.
2. **Check obligations** of the standalone addon (live/uncertain links, payments in `processing`/`needs_review`, protected services). Resolve them using the standalone addon's own wind-down tools. `php tools/local-cutover.php verify-legacy` lists the counts.
3. **Deactivate the standalone addon** (Setup ▸ Addon Modules). Its own refusal logic protects in-flight money/protection.
4. **Retire its files:** `powershell tools\retire-legacy.ps1 -Module md_quickpay -BackupDir <backup>` (and `pause_reminders`). Refuses without a file backup.
5. **Upload the suite**, activate it, grant access, re-enter settings, enable features one at a time.
6. **Verify:** Overview shows no conflicts; the payment-URL fingerprint/secrets are unchanged; send a test invoice email.

## Rollback
1. Deactivate MD Billing Suite (refused while obligations exist — see `SAFE-SHUTDOWN.md`).
2. `powershell tools\restore-legacy.ps1 -Module md_quickpay -BackupDir <backup>` restores the original files byte-for-byte.
3. Activate the standalone addon again; it finds its tables, secrets and history exactly where they were. (The extra `mod_md_bsuite_kv` table is harmless.)

## Partial / interrupted migration
`activate()` and `upgrade()` are idempotent: missing tables are recreated, existing rows and secrets are never touched, existing feature states are never silently changed. If the standalone addon is still active, activation is refused with a message naming it.

## Stale WHMCS hook cache
WHMCS keeps a cached list of addons whose `hooks.php` it loads. A cache that still lists a retired addon is harmless: the stub registers nothing (tested with `AddonModulesHooks = "md_quickpay,md_billing_suite"`: exactly one responder).