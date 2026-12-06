# Architecture

## Layout (shipped tree: `modules/addons/mdbillingsuite_whmcs/`)

```
mdbillingsuite_whmcs.php   WHMCS addon entry: config(), activate(), deactivate(), upgrade(), output()
hooks.php              every WHMCS hook registered exactly once, dispatched through Hooks::*
pay.php / webhook.php  Quick Pay endpoints (503 when Quick Pay is inactive or blocked)
core/                  shared infrastructure (small on purpose)
  Kv.php               mod_md_bsuite_kv: feature states, versions, cron heartbeat
  Legacy.php           single-owner guard against the standalone addons
  Obligations.php      read-only counters of what must not be abandoned
  Features.php         states, lazy loading, failure isolation (Features::run)
  Access.php           addon access (role list) and WHMCS permission checks, fail closed
  Lifecycle.php        activate / deactivate / upgrade
  Hooks.php            combined handlers (email, invoice lifecycle, cron, invoice panel)
  AdminRouter.php      Overview / Pause Reminders / Quick Pay / Activity Logs / Settings
features/pause_reminders/   unchanged v0.1 logic (namespace MdBillingSuite\PauseReminders)
features/quick_pay/         unchanged v0.1.0 logic (namespace MdBillingSuite\QuickPay)
docs/                  documentation (directory access denied by .htaccess)
```

Tests, fixtures, tooling and the legacy retirement stubs live **outside** the shipped tree (`tests/`, `tools/`).

## What is shared, what is not

Shared: lifecycle, feature state, hook registration, admin access checks, admin layout, activity logging prefix. **Not shared:** repositories, state machines, locks, reconciliation and recovery of each feature. Payment and hosting-protection records are never mixed in generic tables.

## Tables (names unchanged from the standalone addons)

| Owner | Tables |
|---|---|
| Quick Pay | `mod_md_quickpay_kv` (encrypted signing + webhook secrets, schema version), `_tokens`, `_links`, `_payments` (ledger), `_hits` (rate limit) |
| Pause Reminders | `mod_md_pause_reminders` (invoice pauses), `mod_md_pause_reminder_services` (protection claims), `mod_md_pause_service_state` (original override + restoration state per service), `mod_md_pause_reminder_logs` |
| Suite | `mod_md_bsuite_kv` (`state:<feature>`, `schema_version`, `installed_version`, `heartbeat`) |

No WHMCS table is altered. Nothing is dropped on deactivation. Because the standalone addons use the same tables, **no data is copied during a migration**; ownership changes instead (docs/MIGRATION.md).

## Feature states

| State | New operations | Existing obligations |
|---|---|---|
| `disabled` (default after a clean install) | refused | served |
| `enabled` | allowed | served |
| `draining` | refused | served (used while winding a feature down) |
| `inactive` | refused; hooks/endpoints/cron of the feature do nothing | none may exist — the change is refused otherwise |

"Served" means: payment webhooks and cron reconciliation, ledger recovery, hosting restoration/scheduled release/stale-state repair, `InvoicePaid/Cancelled/Refunded` cleanup, and suppression of reminders that were already paused.

## Hook coordination

| WHMCS hook | Suite handler |
|---|---|
| `EmailPreSend` | Pause Reminders decides first (only an exact reminder template of a paused invoice is aborted). If not aborted, Quick Pay supplies `md_payment_url` (local work only, **never a Razorpay call**). Each part is isolated; any failure ⇒ the email is sent normally. |
| `EmailTplMergeFields` | Quick Pay (lists the merge field in the template editor) |
| `InvoicePaid` / `InvoiceCancelled` / `InvoiceRefunded` | Pause Reminders cleanup (releases only this invoice's claims, restores the service only when the last claim goes), then Quick Pay marks links obsolete (database only) |
| `InvoiceUnpaid`, `InvoiceSplit` | Pause Reminders (flag for review; protection is never transferred) |
| `InvoiceChangeGateway`, `UpdateInvoiceTotal`, `AddInvoiceLateFee`, `AddInvoicePayment` | Quick Pay (queue cancellation of links that no longer match) — guarded against re-entry while the module books its own payment |
| `AfterCronJob` | Quick Pay bounded reconciliation |
| `DailyCronJob` | heartbeat, Pause Reminders reconciliation, Quick Pay housekeeping |
| `AdminInvoicesControlsOutput`, `AdminAreaFooterOutput` | one composed invoice panel (the footer hook is the fallback for WHMCS 8.13's routed invoice page) |

No hook performs a slow external API call. No custom event framework exists: `Features::run($feature, $fn, $default)` is a try/catch around a lazy load.

## Single-owner guarantee (legacy addons)

`Legacy::conflict($feature)` is true while WHMCS has settings rows for the standalone addon **and** its files are not the retirement stubs (marker `MDBS_RETIRED`). While true the feature cannot be enabled, its hooks, cron, endpoints and admin page are inert, and suite activation is refused. Stubs register no hooks, answer 410 on `pay.php`/`webhook.php` and refuse activation. Invoice locks use the same advisory-lock names as the standalone addon (`mdqp:invoice:<id>`), so even a transient overlap cannot book the same payment twice.

## Locking and idempotency (unchanged)

Quick Pay: MySQL advisory lock per invoice, unique ledger row per Razorpay payment id, `UNIQUE(invoice_id, active)` for the one live link, ledger-first booking with crash recovery. Pause Reminders: compare-and-set status transitions in InnoDB tables, verified read-back after every native write, per-service state row as the reference-count anchor.

## Admin access

Addon access (Setup ▸ Addon Modules ▸ Access Control) gates every page. Server-side permission checks: *Manage Invoice* for Pause Reminders and Quick Pay state changes, *Configure Addon Modules* for feature states and Quick Pay secrets. Every POST needs the WHMCS admin token. Verified with real logins (docs/TEST-RESULTS.md).