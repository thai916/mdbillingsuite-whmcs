# MD Billing Suite for WHMCS v0.1.0 — Development Preview

> **Development Preview — Not recommended for production use until real Razorpay integration and target WHMCS compatibility have been verified.**

## Important notice
Use only on an isolated staging WHMCS. A comprehensive independent security audit has **not** been completed. Unverified: real Razorpay API integration (no real test-mode transaction was completed), coexistence with the actual official Razorpay webhook, WHMCS 9.1.2 / 8.8.0 / 8.13.8 compatibility, real invoice email delivery, real hosting server-module integration. The WHMCS 8.13.1 runtime tests ran on PHP 8.4.28, which is **not an officially supported** combination; PHP 7.4 was reviewed statically only. An earlier unexplained transient test failure (`r05`) remains an uncertainty.

## Overview
MD Billing Suite for WHMCS (`mdbillingsuite_whmcs`) is one WHMCS addon with two independently managed internal features: payment-reminder management with hosting protection, and Razorpay guest payments with automatic reconciliation. Both features start **disabled** after activation.

## Included features
**Pause Reminders** — pause/resume payment reminders for a single invoice (exact template + invoice-context match), notes, new due date on resume, history, dashboard.
**Hosting Protection (experimental, off by default)** — native *Override Auto-Suspend* with the original setting saved first, every write verified by read-back, reference counting over several invoices, scheduled release, conflict detection (administrator changes are never overwritten), recovery of failed/interrupted operations.
**Quick Pay** — permanent revocable payment URL (`{$md_payment_url}`) for invoice emails; confirmation page before a Razorpay Payment Link is created on demand (INR, 7–60 day validity, default 30); reuses the official gateway's credentials; complements — does not replace or modify — the official Razorpay gateway.
**Payment reconciliation** — dedicated signed webhook (`payment_link.paid` / `cancelled` / `expired`), independent API verification, ledger-first booking under a per-invoice lock, duplicate prevention, crash and cron recovery, manual review of unexpected payments, no automatic refunds.

## Installation
Download `mdbillingsuite_whmcs-0.1.0-development-preview.zip` and its `.sha256`, verify the checksum, extract into the WHMCS root (`modules/addons/mdbillingsuite_whmcs/`), activate under *Setup ▸ Addon Modules*, grant roles under *Access Control*, then enable each feature under *Addons ▸ MD Billing Suite for WHMCS ▸ Settings*. See the README and `docs/INSTALLATION.md`. Endpoints: `/modules/addons/mdbillingsuite_whmcs/pay.php` and `/modules/addons/mdbillingsuite_whmcs/webhook.php`.

## Testing (WHMCS 8.13.1 + PHP 8.4.28 for everything that boots WHMCS; Razorpay mocked)
| Tier | Result |
|---|---|
| PHP syntax, 123 files | clean on 8.1.10 and 8.4.28 |
| Unit — Pause Reminders | 125 tests / 812 assertions (8.1.10 and 8.4.28) |
| Unit + mocked API — Quick Pay | 68 (8.1.10 and 8.4.28) |
| WHMCS runtime | 294 |
| Real administrator UI (temporary admins) | 17 |
| Installation ZIP | the same runtime + UI suites re-run from the extracted ZIP (an install check, not additional coverage) |
| Reproducible build | two builds byte-identical |
| Real Razorpay, WHMCS 9.1.2, production | **not performed** |

The release package: 89 files, 176,316 bytes, SHA-256 `51eae140ab69748efaab5862bef8fb66ceb3a267bc00e15ef010c1b2cc5aec79`.

## Known limitations
Real Razorpay test-mode verification, official-webhook coexistence (the isolation relies on Quick Pay never setting the official `whmcs_order_id` note; the official `isset(invoice_id)` guard is not a protection because Payment Link payments carry `invoice_id: null`), cross-channel duplicate payments, WHMCS 9.1.2, real mail, real server module and a supported PHP/WHMCS pairing are all **open production blockers**. See `docs` and the pre-production checklist.

## Security and operational notice
No independent security audit has been done; the included `SECURITY-AUDIT.md` is only the developer's own review. Back up before use, follow `SAFE-SHUTDOWN.md` before deactivating.

## Licence
AGPL-3.0-only. Developed by Yak Brains for Monlam Designs. Independent third-party extension — not an official WHMCS or Razorpay product and not endorsed by either.