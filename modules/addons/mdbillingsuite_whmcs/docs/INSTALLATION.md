# Installation

> Development Preview. Use a staging copy first. Back up files and database.

## 0. Before you start
* If the standalone **MD Quick Pay** or **MD Pause Reminders** addon is installed, follow `MIGRATION.md` instead.
* Quick Pay needs the **official Razorpay gateway** installed, activated and configured (the suite reads its key id/secret; it never stores or replaces them). Without it Quick Pay stays dormant and Pause Reminders works normally.

## 1. Upload and activate
1. Upload the ZIP contents so you get `modules/addons/mdbillingsuite_whmcs/` (nothing else is in the archive).
2. *Setup ▸ Addon Modules ▸ MD Billing Suite ▸ Activate*. This creates the tables, generates the two Quick Pay secrets (once, never regenerated) and sets **both features to `disabled`**.
3. Under **Access Control** grant your administrator roles access. Roles need the WHMCS permissions *Manage Invoice* (pause/revoke/reconcile) and *Configure Addon Modules* (states, secrets).
4. Check that the WHMCS cron runs (at least daily; every 5 minutes recommended for Quick Pay).

## 2. Configure (Setup ▸ Addon Modules ▸ Configure)
| Field | Meaning |
|---|---|
| Pause Reminders: enable hosting protection (EXPERIMENTAL) | allows protecting services (native Override Auto-Suspend). Off by default. |
| Pause Reminders: additional reminder templates | exact names of extra *invoice*-type templates to treat as reminders |
| Quick Pay: Razorpay link validity | 7–60 days (default 30). The permanent URL itself never expires. |
| Quick Pay: allow TEST keys / apply test payments | **staging only**. Leave off in production. |
| Quick Pay: visitor IP source | `remote_addr` unless behind a trusted proxy/CDN (then pick the header your proxy sets) |
| Quick Pay: allow http:// System URL | development only |

## 3. Enable the features independently
*Addons ▸ MD Billing Suite ▸ Settings*: set each feature to `enabled` when ready. They do not depend on each other.

### Pause Reminders
Open an invoice → **MD Billing Suite** panel → *Configure* → pause, optional note, optional hosting protection. See `PAUSE-REMINDERS-GUIDE.md`. Hosting protection also needs the setting above.

### Quick Pay
1. *Addons ▸ MD Billing Suite ▸ Quick Pay* shows the **webhook URL** and (via *Reveal*) the **webhook secret**.
2. In the Razorpay dashboard create a **separate** webhook (not the official module's) with that URL and secret, events `payment_link.paid`, `payment_link.cancelled`, `payment_link.expired`.
3. Add the button snippet from `README.md` to your invoice email templates (*Invoice Created*, *Invoice Payment Reminder*, …). Nothing is edited automatically.
4. Set Quick Pay to `enabled`. The invoice panel now shows the permanent URL (Copy / WhatsApp share). The Razorpay link is created only when the customer presses *Continue to Payment*.

## 4. Payment reconciliation
Payments are booked only after the Razorpay API confirms status, amount, currency and association. Anything unexpected is kept in the ledger (*Payments needing attention*) — never discarded, never refunded automatically. Details: `QUICKPAY-RECONCILIATION.md`.

## 5. Upgrade, rollback, removal
* **Upgrade:** upload the new files over the old; WHMCS runs `upgrade()` (idempotent, keeps data and secrets).
* **Rollback of an upgrade:** restore the previous files; tables are forward-compatible within 0.1.x.
* **Removal:** follow `SAFE-SHUTDOWN.md` first. Deleting the files while obligations exist is unsafe.