# MD Billing Suite for WHMCS

**Invoice, Payment & Billing Automation for WHMCS** — version **0.1.0 — Development Preview**
Developed by **Yak Brains** for **Monlam Designs** · Licence **AGPL-3.0-only** · module id `mdbillingsuite_whmcs` (installs to `modules/addons/mdbillingsuite_whmcs/`)

One lightweight WHMCS addon with two independently managed features:

| Feature | What it does |
|---|---|
| **Pause Reminders** | Pause the automatic payment reminders of an individual invoice (e.g. while a project is in progress), resume them with a new due date, and optionally protect the invoice's hosting services from automatic suspension/termination through WHMCS's native *Override Auto-Suspend* (reference-counted, restored exactly, never silently overwritten). |
| **Quick Pay** | A permanent, revocable, login-free payment URL for invoice emails (`{$md_payment_url}`) that creates a **Razorpay Payment Link** on demand and reconciles the verified payment back into WHMCS. It is a companion to the official Razorpay gateway — not a gateway, nothing of the official module is modified. |

It consolidates **MD Pause Reminders v0.1** and **MD Quick Pay v0.1.0** (both kept unchanged in their own repositories). Existing table names, secrets and tested business logic were preserved; only the lifecycle, hook registration, administration and safety glue are new.

> **Development Preview.** Not production-ready. Real Razorpay test-mode integration, coexistence with the official Razorpay webhook, WHMCS 9.1.2 and real email delivery are **not verified** — see `docs/KNOWN-LIMITATIONS.md` and `docs/PRE-PRODUCTION-CHECKLIST.md`.

## Safety model in one paragraph

After a clean installation **both features are disabled for new operations**. Disabling (or "draining") a feature only stops *new* pauses/protections/payment links; payment reconciliation, hosting restoration, scheduled expiries and cron recovery **always continue**. A feature can only become *inactive*, and the suite can only be deactivated, when no obligations remain. A failure in one feature never disables the other. The standalone addons share table names with the suite, so they must be **retired** (see `docs/MIGRATION.md`); the suite refuses to run a feature while the matching standalone addon is still active.

## Requirements

WHMCS 8.x with PHP ≥ 7.4 (statically reviewed; runtime-tested only on WHMCS 8.13.1 / PHP 8.4.28 — see `docs/TEST-RESULTS.md`), PHP extensions `curl`, `openssl`, `json`, `hash` (Quick Pay), MySQL/MariaDB with `GET_LOCK`, WHMCS cron, the **official Razorpay gateway installed and configured** (Quick Pay only), HTTPS System URL (production).

## Documentation

`docs/INSTALLATION.md` · `docs/MIGRATION.md` · `docs/SAFE-SHUTDOWN.md` · `docs/ARCHITECTURE.md` · `docs/SECURITY-AUDIT.md` · `docs/TEST-RESULTS.md` · `docs/KNOWN-LIMITATIONS.md` · `docs/PRE-PRODUCTION-CHECKLIST.md` · `docs/IMPLEMENTATION-PLAN.md` · feature guides `docs/PAUSE-REMINDERS-GUIDE.md`, `docs/QUICKPAY-RECONCILIATION.md`.

## Payment button for invoice email templates (unchanged merge field)

```smarty
{if $md_payment_url}
<p style="margin: 20px 0;">
    <a style="background-color: #3395ff; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 4px; font-weight: bold; display: inline-block;" href="{$md_payment_url}">
        Pay Online (UPI, Netbanking, Credit/Debit Card)
    </a>
</p>
{/if}
```

Templates are never edited automatically. The merge field is empty (and the email is sent normally) whenever the invoice is not payable online or anything goes wrong.