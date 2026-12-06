# Changelog

## [0.1.0] - Development Preview

First release of **MD Billing Suite for WHMCS** (addon identifier mdbillingsuite_whmcs; internal pre-release builds used md_billing_suite, see docs/MIGRATION.md), consolidating MD Pause Reminders v0.1 and MD Quick Pay v0.1.0.

### Added
- Single addon `mdbillingsuite_whmcs` with shared core: lifecycle, feature states (`disabled` default / `enabled` / `draining` / `inactive`), failure-isolating hook dispatcher, unified admin area (Overview, Pause Reminders, Quick Pay, Activity Logs, Settings), cron heartbeat warning.
- Combined `EmailPreSend` handling: reminder suppression first (aborts only that email), otherwise Quick Pay supplies `{$md_payment_url}`.
- One composed MD Billing Suite panel on the admin invoice page (reminder status, hosting protection, payment URL, Copy, WhatsApp share link). WHMCS 8.13.1 renders invoices on a routed page that does not dispatch `AdminInvoicesControlsOutput`, so the panel is also emitted through `AdminAreaFooterOutput` there.
- Ownership guard against the standalone addons that share the table names (`Legacy`), retirement stubs (`tools/legacy-retire`), `retire-legacy.ps1` / `restore-legacy.ps1`, `local-cutover.php`.
- State-changing Pause Reminders requests now additionally require the WHMCS role permission *Manage Invoice* (server-side); state/settings changes require *Configure Addon Modules*.
- Dedicated endpoints `pay.php` / `webhook.php` inside the suite (503 while Quick Pay is inactive or blocked).
- Reproducible build with an explicit manifest, content checks and SHA-256.

### Changed
- PHP namespaces renamed (`MdBillingSuite\PauseReminders`, `MdBillingSuite\QuickPay`) and guard constants renamed (`MDBS_QP_LIB`, `MDBS_TESTING`) so the suite can never redeclare the standalone classes.
- Quick Pay's on/off switch is now the feature state (kept in `mod_md_bsuite_kv`, survives deactivation) instead of an addon field.
- Pause Reminders: new pauses/protections are refused unless the feature is `enabled`; existing ones keep being honoured and can always be resumed.

### Unchanged on purpose
- All table names, the Razorpay notes key `md_qp_invoice_id` (never `whmcs_order_id`), HMAC sub-key labels (issued payment URLs and the configured Razorpay webhook stay valid), the hosting-protection state machine and the payment processor.

### Verified / not verified
See `docs/TEST-RESULTS.md`, `docs/SECURITY-AUDIT.md` and `docs/KNOWN-LIMITATIONS.md`. Real Razorpay test-mode, official-webhook coexistence, WHMCS 9.1.2 and real email delivery remain **release blockers**.