# Safe shutdown and recovery

WHMCS 8.13.1 **honours** an addon's refusal to deactivate (verified through the real *Setup ▸ Addon Modules* screen: with a live payment link the addon stayed active and the reason was shown). This is **not verified on WHMCS 9.1.2** — until it is, treat the procedures below as mandatory and the *Settings* page counters ("N outstanding obligation(s)") as the pre-flight check. The tables, ledgers, history and signing secrets are **never dropped** by any step.

## Disable Pause Reminders (keep the addon)
1. *Settings*: set Pause Reminders to **draining** (no new pauses/protections; everything existing keeps working).
2. Resume or release what you no longer want: *Pause Reminders ▸ Hosting protection ▸ Prepare for deactivation* releases every claim and restores every service it safely can. Services in **conflict**/**error** need an explicit decision (*Restore saved settings* or *Keep current settings*).
3. When *Services with active protection*, *Open protection claims* are 0, you may set the feature **inactive** (refused otherwise). Invoices that are still *paused* will send their reminders normally again once the feature is inactive — resume them first if you want a controlled restart.

## Disable Quick Pay (keep the addon)
1. Set Quick Pay to **draining** (no new links; webhooks/cron/reconciliation continue; existing permanent URLs show "not available").
2. *Quick Pay ▸ Wind down: cancel all live links*, then *Run reconciliation now* until *Live links* is 0.
3. Resolve every payment in *Payments needing attention* (retry or mark resolved with a note).
4. Only then set **inactive**. While inactive, `webhook.php` answers 503 — Razorpay retries; reconcile any missed payment before switching on again (cron does it automatically).

## Deactivate the whole suite
Allowed only when: no live/uncertain/cancel-pending links, no payment in `processing` or unreviewed `needs_review`, and every protected service restored. The deactivation step itself runs the Pause Reminders "prepare" restoration **only after** the Quick Pay checks pass (a refusal never half-restores). Afterwards WHMCS removes only its own settings rows; the addon-field settings are lost, the feature states in `mod_md_bsuite_kv` are kept.

## Remove the files
Only after the suite is deactivated. Without the files WHMCS continues to run (verified); the Razorpay webhook would hit a missing file, so remove/disable the webhook in Razorpay first. Keep a database backup: the ledger and signing secrets are the only copy of that history.

## Emergency: a service stays protected
*Pause Reminders ▸ Hosting protection* lists the service with its saved original (`original_override_status/date`). *Restore saved settings* writes the original back (verified by read-back). Manual equivalent: *Services ▸ Edit* — untick *Override Auto-Suspend* (or set the saved date). The daily cron also retries failed restorations every 6 hours.

## Emergency: Quick Pay money problem
Never delete ledger rows. A captured payment that is not booked stays visible under *Payments needing attention* with the reason; book it manually in WHMCS (Add Payment, transaction id = Razorpay payment id) and mark it *resolved*. Refunds are manual in Razorpay.

## Rollback after a failed upgrade / migration
Restore the previous files (and, for a standalone rollback, `tools\restore-legacy.ps1`); see `MIGRATION.md`.