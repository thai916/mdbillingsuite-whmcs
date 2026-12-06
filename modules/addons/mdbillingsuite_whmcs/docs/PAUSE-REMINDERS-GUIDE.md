> Carried over from MD Pause Reminders v0.1 and adapted: the pages now live under *Addons > MD Billing Suite > Pause Reminders*. A feature that is not `enabled` (Settings page) refuses new pauses/protections but keeps serving existing ones.

# User Guide

> Development Preview. Hosting protection is verified against WHMCS 8.13.1 (native suspension/termination automation, test server module) but NOT on WHMCS 9.1.2 or a real hosting server; see KNOWN-LIMITATIONS.md.

## Typical project workflow

1. Create the invoice and record the advance payment as usual in WHMCS. The invoice stays *Unpaid* with the remaining balance.
2. Open the invoice. In the **MD Pause Reminders** panel click **Configure**.
3. Tick **Pause payment reminders**, write an internal note (for example "Website build, due early February") and click **Save Settings**.
4. During the project the client receives no payment reminder emails for this invoice. Other invoices for the same client are unaffected, and so are invoice, payment, receipt, hosting, domain and support emails.
5. When the project is finished, click **Resume Payment Reminders**.

## The invoice page panel

The panel on the WHMCS invoice page shows whether reminders are *Active*, *Paused*, *Resumed* or *Closed*, and how many hosting services are protected. **Configure / Manage** opens the per-invoice page; **Resume Payment Reminders** opens the confirmation page.

## The per-invoice page

Shows the invoice number, status, total, amount paid (including applied credit), outstanding balance, due date, reminder status, who paused it and when, and:

- **Pause payment reminders** and **Reason / internal notes**.
- **Do not suspend hosting** (experimental) with the eligible hosting services. Only invoice items of type *Hosting* that belong to the invoice's client are listed; nothing is guessed from descriptions or domain names. Domains, product addons and manual line items are not eligible. If a service already has its own Override Auto-Suspend setting, it is kept and restored when protection is released.
- **Release hosting protection** (after reminders have been resumed) and **View history**.

Reminders can only be paused on an *Unpaid* invoice with an outstanding balance. Pausing is always an explicit administrator action; a partial payment never pauses or resumes anything by itself.

## Resuming reminders

The confirmation page shows the outstanding balance, the original due date, a **New payment due date** (default: seven days from today; today or any later date is accepted), **Send payment reminder immediately** (default on) and, if hosting is protected, three choices:

| Choice | Effect |
|---|---|
| Release hosting protection on *date* (default) | Default date is seven days after the new due date. Released automatically earlier if the invoice is fully paid. Released by the daily reconciliation (WHMCS cron). |
| Keep hosting protected until fully paid | Released automatically when the invoice is paid. |
| Release immediately | Original service settings restored right away. |

WHMCS suspends services based on each service's own *Next Due Date* and your automation settings, not only on the invoice due date. If a service is already past its Next Due Date, releasing protection could allow suspension (or termination) on the next cron run; the page shows a warning in that case.

What happens on confirm: the invoice due date is updated with the WHMCS API and verified → the pause is removed → your hosting choice is applied → the reminder is sent if requested. If the due date cannot be updated, nothing else happens and the invoice stays paused. If only the email fails, reminders are still resumed, the failure is shown, and a **Retry sending reminder** button appears on the invoice page. Submitting the form twice does not send two emails.

After resuming, normal WHMCS automation continues from the new due date according to your global reminder settings and cron schedule. Reminders suppressed earlier are **not** re-sent.

## When the invoice is paid, cancelled, refunded or deleted

The pause ends, hosting protection owned by the invoice is released (original service settings restored if no other invoice still needs them) and the history is kept. This runs from the payment/cancellation/refund hooks; deleted invoices are detected by the daily reconciliation. A re-opened invoice is **not** re-protected automatically.

If an invoice was split, reassigned, or its hosting item was removed, the record is flagged **Needs review**; protection is never moved silently.

## Dashboard (Addons → MD Pause Reminders)

- Summary: invoices with paused reminders, protected services, awaiting final payment, items requiring attention, outstanding balance **per currency** (currencies are never added together).
- Filters: All managed, Reminders paused, Hosting protected, Reminders resumed, Awaiting final payment, Completed, Requires attention. Search by invoice number, client or notes; sort by column; paginate.
- A grey "45+ days" marker shows invoices paused for a long time. It is informational only; nothing changes automatically.
- **Run reconciliation now** performs the same checks as the daily cron.

## Hosting protection page

Lists every service the module has touched with its state (*Protected*, *Restored*, *Error*, *Conflict*), the original override, the current override and the invoices involved. For *Error* or *Conflict*:

- **Retry restoration** – try again to put the original settings back.
- **Restore original settings** – overwrite the current native settings with the saved original (explicit decision).
- **Keep current settings** – leave the service as it is now and close the record.

The module never overwrites a native override that was changed by an administrator while protection was active without one of these explicit decisions.

## Things this module does not do

It does not change invoice amounts, taxes, credits, transactions, global settings, email templates or core files. It does not pause late fees, automatic payment collection, automatic invoice cancellation or domain expiry, does not stop manual suspension, and does not unsuspend services.
