# Migration from the standalone addons

The standalone **MD Quick Pay** (`md_quickpay`) and **MD Pause Reminders** (`pause_reminders`) share their table names with the suite on purpose: **no data is copied or renamed**. Migration = *retire the old code, activate the suite*. Two code bases must never process the same records, so ownership is enforced three ways: (1) the suite refuses to activate/enable a feature while the matching standalone addon is active; (2) retirement stubs replace the old entry points; (3) both use the same invoice lock names.

## Settings and secrets
* Quick Pay's **token signing secret and webhook secret stay in `mod_md_quickpay_kv`** (WHMCS-encrypted) — they are never regenerated, so issued payment URLs and the Razorpay webhook secret stay valid. Verify with a fingerprint (docs/TEST-RESULTS.md shows how it was done locally).
* Standalone **addon-field settings** (`tbladdonmodules`, e.g. `enabled`, `expiry_days`, `allow_test_keys`, `enable_hosting_protection`) live under the old module id and are **not copied automatically**; re-enter them under the suite (the old `enabled` becomes the feature state). WHMCS deletes them anyway when the old addon is deactivated.
* The standalone `access` role list is per module: grant roles again under *Access Control* for `mdbillingsuite_whmcs`.

## Public URLs and webhooks (read before cutting over)
* Payment URLs have the form `…/modules/addons/<module>/pay.php?token=…`. The token stays valid but **the path changes** to `mdbillingsuite_whmcs`. The retired `md_quickpay/pay.php` answers **410 Gone**. If any URL was already sent to customers, or a Razorpay webhook already points at `…/md_quickpay/webhook.php`, you must either regenerate/send new links, update the webhook URL, **or** keep a forwarding shim (not shipped; ask for the smallest one: a 4-line `require` of the suite's `pay.php`/`webhook.php` in the old directory).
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
WHMCS keeps a cached list of addons whose `hooks.php` it loads. A cache that still lists a retired addon is harmless: the stub registers nothing (tested with `AddonModulesHooks = "md_quickpay,mdbillingsuite_whmcs"`: exactly one responder).
## Identifier change: `md_billing_suite` → `mdbillingsuite_whmcs` (pre-release builds only)

Internal builds before the first public release used the addon identifier `md_billing_suite`. The final identifier is **`mdbillingsuite_whmcs`** (directory `modules/addons/mdbillingsuite_whmcs/`, main file `mdbillingsuite_whmcs.php`, functions `mdbillingsuite_whmcs_*`). Nothing else changed: table names (`mod_md_quickpay_*`, `mod_md_pause_*`, `mod_md_bsuite_kv`), PHP namespaces, the Razorpay notes key `md_qp_invoice_id`, the merge field `{$md_payment_url}`, lock names and HMAC labels are identical, so **secrets, tokens, feature states and all operational records carry over untouched** (the secrets are encrypted with the WHMCS key, not with the module id).

If you ran a pre-release build:
1. Back up (files, `mod_md_*`, `tbladdonmodules`, `tblconfiguration` rows).
2. Make sure there are no obligations (live links, payments in review, protected services) — see `SAFE-SHUTDOWN.md`.
3. *Deactivate* the old `md_billing_suite` addon (its own refusal logic applies).
4. `powershell tools\retire-legacy.ps1 -Module md_billing_suite -BackupDir <backup>` (stubs register no hooks and answer 410). Until retired, the new addon **blocks both features** and says why (the old identifier is a registered predecessor).
5. Upload the new addon, *Activate* it, grant roles under *Access Control* for `mdbillingsuite_whmcs`, re-enter addon-field settings (WHMCS drops them at deactivation), re-check each feature state (they are preserved in `mod_md_bsuite_kv`).
6. Public URLs change path: `…/modules/addons/mdbillingsuite_whmcs/pay.php?token=…` and webhook `…/mdbillingsuite_whmcs/webhook.php`. Tokens stay valid. No legacy forwarding shim is shipped: on the only installation where this was verified (local development) no payment URL had been issued and no Razorpay webhook existed. **If you ever issued URLs or registered a webhook under the old path, update the webhook URL in Razorpay and re-send/regenerate links, or add a forwarding shim for the pay page only** — never blindly redirect webhook POSTs (signature verification happens on the receiving endpoint; Razorpay does not follow redirects for POST deliveries reliably).
7. Rollback: deactivate the new addon, `tools\restore-legacy.ps1 -Module md_billing_suite -BackupDir <backup>`, activate the old identifier. The tables are shared and unchanged.