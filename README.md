# MD Billing Suite for WHMCS

**Invoice, Payment & Billing Automation for WHMCS** — developed by **Yak Brains** for Monlam Designs · AGPL-3.0-only · free and open source

> ## ⚠️ Development Preview
> **Development Preview — Not recommended for production use until real Razorpay integration and target WHMCS compatibility have been verified.**
> * Real Razorpay API integration has **not** been tested; no real Razorpay test-mode transaction has been completed.
> * Coexistence with the actual official Razorpay webhook is **unverified**.
> * WHMCS 9.1.2, 8.8.0 and 8.13.8 compatibility is **unverified**.
> * The WHMCS 8.13.1 runtime tests ran on PHP 8.4.28, which is **not an officially supported** WHMCS/PHP combination. PHP 7.4 was reviewed statically only.
> * Real invoice email delivery and real hosting-server-module integration are **unverified**.
> * One earlier transient test failure (`r05`) was never explained.
> * A comprehensive **independent security audit has not been completed**.
> Use an isolated staging installation only.

## Overview
One WHMCS addon (`mdbillingsuite_whmcs`) containing two independently managed internal features:

| Feature | Purpose |
|---|---|
| **Pause Reminders** (with **Hosting Protection**) | Pause the automatic payment reminders of individual invoices, resume them with a new due date, and optionally keep the invoice's hosting services from being suspended/terminated by WHMCS automation in the meantime. |
| **Quick Pay** (with **Payment Reconciliation**) | A permanent, revocable, login-free payment URL for invoice emails that creates a **Razorpay Payment Link** on demand and books the verified payment back into WHMCS. It *complements* the official Razorpay gateway; it is not a gateway and does not modify, fork or replace it. |

It consolidates two earlier standalone projects (MD Pause Reminders v0.1, MD Quick Pay v0.1.0), which are kept only as historical references.

## Features
**Pause Reminders** — suppress reminders for one invoice only (exact template match, invoice-type check, no numeric-ID collisions; creation/receipt emails and other invoices are untouched) · pause notes · resume with a new due date and optional immediate reminder · history · dashboard.

**Hosting Protection (experimental, off by default)** — uses WHMCS's native *Override Auto-Suspend* (indefinite `0000-00-00`) · saves the original setting first and verifies every write by reading it back · reference-counted across several invoices · scheduled release · restores the original exactly, never overwrites a setting an administrator changed meanwhile (conflict screen) · recovery of interrupted/failed operations.

**Quick Pay** — permanent HMAC-bound token URL `{$md_payment_url}` · GET shows a minimal confirmation page, only a POST creates the Razorpay link (so email scanners cannot create links) · INR only, full outstanding balance, Razorpay link validity 7–60 days (default 30) · reuse/cancel/replace of links as the invoice changes · reuses the official gateway's Razorpay credentials · rate limiting.

**Payment Reconciliation** — dedicated webhook with HMAC signature check · every payment is independently verified through the Razorpay API (status, amount, currency, association) before booking · ledger row first, per-invoice lock, unique per payment id, crash recovery, cron recovery · unexpected payments are preserved for manual review; **no automatic refunds** · test/live isolation.

**Shared** — independent feature states (`disabled` by default → `enabled` → `draining` → `inactive`), failure isolation between features, one admin area (Overview, Pause Reminders, Quick Pay, Activity Logs, Settings), one panel on the admin invoice page.

## Compatibility
| | Status |
|---|---|
| WHMCS 8.13.1 | tested (runtime + real admin UI), **with PHP 8.4.28 — an officially unsupported pairing**; success there is not a compatibility claim |
| PHP 8.1.10, 8.4.28 | syntax + pure-logic tests only (8.1.10 cannot boot WHMCS locally: no ionCube loader) |
| PHP 7.4 | static review only, never run |
| WHMCS 9.1.2 (intended primary target), 8.8.0, 8.13.8 | **intended, not verified** |
| Razorpay | mocked API only; official `razorpay-whmcs` module required for Quick Pay but **never run alongside** |

## Installation
1. Download `mdbillingsuite_whmcs-0.1.0-development-preview.zip` and its `.sha256` from the [GitHub release](../../releases) and verify the checksum.
2. Extract into the WHMCS root so you get **`modules/addons/mdbillingsuite_whmcs/`** (main file `mdbillingsuite_whmcs.php`).
3. *Setup ▸ Addon Modules ▸ MD Billing Suite for WHMCS ▸ Activate*. Tables are created and both features start **disabled**.
4. Under **Access Control** grant your administrator roles access. Roles need the WHMCS permissions *Manage Invoice* and *Configure Addon Modules* for state changes.
5. Make sure the WHMCS cron runs. Details: [`docs/INSTALLATION.md`](modules/addons/mdbillingsuite_whmcs/docs/INSTALLATION.md).

## Configuration
*Addons ▸ MD Billing Suite for WHMCS ▸ Settings* switches each feature independently. Addon fields (Setup ▸ Addon Modules ▸ Configure): hosting protection on/off, extra reminder templates, long-pause indicator, Razorpay link validity, allow test keys, apply test payments (staging only), visitor-IP source, allow `http://` (development only).

## Quick Pay setup
1. Install, activate and configure the **official Razorpay gateway** (Quick Pay reuses its key id/secret; they are never stored or modified by this addon).
2. In *Addons ▸ MD Billing Suite for WHMCS ▸ Quick Pay* copy the **webhook URL** and reveal the **separate webhook-signing secret** (not the official module's secret).
3. In Razorpay create a **new webhook**: URL `https://<your-whmcs>/modules/addons/mdbillingsuite_whmcs/webhook.php`, that secret, events **`payment_link.paid`, `payment_link.cancelled`, `payment_link.expired`**. Payment page: `…/modules/addons/mdbillingsuite_whmcs/pay.php?token=…` (URLs are built from your WHMCS System URL; HTTPS required).
4. Add the button to your invoice email templates (nothing is edited automatically; the merge field name is unchanged):
```smarty
{if $md_payment_url}
<p style="margin: 20px 0;">
    <a style="background-color: #3395ff; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 4px; font-weight: bold; display: inline-block;" href="{$md_payment_url}">
        Pay Online (UPI, Netbanking, Credit/Debit Card)
    </a>
</p>
{/if}
```
5. Set Quick Pay to **enabled**. Validate in Razorpay **test mode** on staging first (allow test keys + apply test payments, staging only) — see the pre-production checklist. Reconciliation: [`docs/QUICKPAY-RECONCILIATION.md`](modules/addons/mdbillingsuite_whmcs/docs/QUICKPAY-RECONCILIATION.md).

## Pause Reminders and Hosting Protection
Open an invoice → *MD Billing Suite for WHMCS* panel → *Configure*: tick **Pause payment reminders**, add a note, optionally **Do not suspend hosting** (needs the addon field *enable hosting protection*; only *Hosting*-type invoice items of the same client are eligible). Resume from the panel: choose a new due date and when protection is released (on a date, when fully paid, or immediately). Protection is reference-counted; the original setting is restored when the last invoice releases it. A reminder pause never expires by itself — administrators remain responsible for resuming. See [`PAUSE-REMINDERS-GUIDE.md`](modules/addons/mdbillingsuite_whmcs/docs/PAUSE-REMINDERS-GUIDE.md).

## Security and operational safeguards
CSRF token on every admin POST, server-side permission checks (not only hidden buttons), output escaping, signature-verified webhooks, tokens HMAC-bound to invoice/owner/seed, secrets encrypted with WHMCS and kept in their own table, per-invoice locking, ledger-first booking, failure isolation, and a build that refuses credentials, mocks and unexpected files. These are implemented safeguards verified by the project's own tests — **not** the result of an independent audit.

## Safe shutdown and rollback
Set a feature to **draining** (no new operations; reconciliation, restoration, scheduled releases and cron recovery continue), resolve outstanding items, then **inactive**/deactivate — both are refused while obligations exist. Never drop tables. Procedures: [`SAFE-SHUTDOWN.md`](modules/addons/mdbillingsuite_whmcs/docs/SAFE-SHUTDOWN.md), [`MIGRATION.md`](modules/addons/mdbillingsuite_whmcs/docs/MIGRATION.md) (includes the `md_billing_suite` → `mdbillingsuite_whmcs` identifier change and rollback).

## Known limitations (production release blockers)
Real Razorpay test-mode run · coexistence with the real official webhook (current isolation is a design-level mitigation: Quick Pay never sets the official gateway's `whmcs_order_id` note; the official `isset(invoice_id)` guard does **not** protect because Payment Link payments carry `invoice_id: null`) · WHMCS 9.1.2 · real mail delivery · real hosting server module · supported WHMCS/PHP pairing · independent security audit. Two separate captured payments for one invoice are kept for review, never booked automatically or refunded. Full list: [`KNOWN-LIMITATIONS.md`](modules/addons/mdbillingsuite_whmcs/docs/KNOWN-LIMITATIONS.md), checklist: [`PRE-PRODUCTION-CHECKLIST.md`](modules/addons/mdbillingsuite_whmcs/docs/PRE-PRODUCTION-CHECKLIST.md).

## Test results (details: [`TEST-RESULTS.md`](modules/addons/mdbillingsuite_whmcs/docs/TEST-RESULTS.md))
| Tier | Result |
|---|---|
| PHP syntax (123 files) | clean on 8.1.10 and 8.4.28 |
| Unit — Pause Reminders | 125 tests / 812 assertions (8.1.10, 8.4.28) |
| Unit + mocked API — Quick Pay | 68 (8.1.10, 8.4.28) |
| WHMCS runtime (WHMCS 8.13.1, PHP 8.4.28, mocked Razorpay) | 294 |
| Real admin UI (temporary admins) | 17 |
| ZIP install | the same runtime suites re-run from the ZIP (an install check, not extra coverage) |
| Real Razorpay / WHMCS 9.1.2 / production | **not performed** |

## Documentation
[`modules/addons/mdbillingsuite_whmcs/docs/`](modules/addons/mdbillingsuite_whmcs/docs): INSTALLATION, MIGRATION, SAFE-SHUTDOWN, ARCHITECTURE, SECURITY-AUDIT (developer review, not an audit), TEST-RESULTS, KNOWN-LIMITATIONS, PRE-PRODUCTION-CHECKLIST, IMPLEMENTATION-PLAN, feature guides.

## Repository layout and development
`modules/addons/mdbillingsuite_whmcs/` (ships) · `tests/` · `tools/` (reproducible `build.php`, manifest, deploy/retire/restore scripts). Tests need a local WHMCS with ionCube; see `tests/run-all.ps1`. Test code, doubles and fixtures are never packaged.

## Licence
**AGPL-3.0-only** — see [`LICENSE`](LICENSE). Copyright © 2026 Yak Brains; original copyright notices are preserved.

## Credits
Developed by **Yak Brains** for **Monlam Designs**.

## Disclaimer
Independent third-party extension. It is **not** an official WHMCS or Razorpay product and is not endorsed by WHMCS or Razorpay. Provided without warranty.