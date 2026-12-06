# Troubleshooting and manual recovery

> Development preview — WHMCS runtime compatibility has not yet been verified.

## Reminders are still being sent for a paused invoice

1. Is the pause active? The invoice panel must show **Paused** and the dashboard row status must be *Paused* (not *Resumed* or *Completed*).
2. Is the template name an exact match? Compare the name in *System Settings → Email Templates* with `Invoice Payment Reminder`, `First/Second/Third Invoice Overdue Notice`. Renamed templates must be listed under *Additional reminder email templates* in the addon configuration and be of type *Invoice*.
3. Check *Utilities → Logs → Activity Log* for `MD Pause Reminders: reminder suppression check failed`. On a database error the module fails open (the email is sent) so that normal WHMCS mail is never blocked.
4. Make sure the addon is **active**; hooks only load for active addons.
5. Suppressions are recorded once per invoice, template and day on the invoice's *View history* page (`Payment reminder suppressed`).

## I need to send a reminder manually while paused

Manual and automated reminders use the same template, so both are blocked while paused. Click **Resume Payment Reminders** first (this also changes the due date and can send the reminder).

## A hosting service has an override I did not expect

Open **Addons → MD Pause Reminders → Hosting protection**.

- *Protected*: an invoice still holds protection. Release it from that invoice or click **Release all and restore settings**.
- *Error*: restoration failed (the reason is shown). Fix the cause and use **Retry restoration**, or **Restore original settings**.
- *Conflict*: the native override was changed while the addon had it protected. Choose **Restore original settings** or **Keep current settings**.

### Fully manual recovery (database or admin area)

The original values are kept in `mod_md_pause_service_state`:

```sql
SELECT service_id, original_override_status, original_override_date,
       restoration_status, details
FROM mod_md_pause_service_state
WHERE restoration_status <> 'restored';
```

Then open the service under *Clients → Products/Services* and set **Override Auto-Suspend** to match `original_override_status` and `original_override_date` (`0000-00-00` means no expiry date; status `0` means the checkbox is off). After correcting it:

```sql
UPDATE mod_md_pause_service_state SET restoration_status = 'restored'
WHERE service_id = <ID>;
UPDATE mod_md_pause_reminder_services SET protection_status = 'released'
WHERE service_id = <ID> AND protection_status IN ('active','pending');
```

Take a database backup before running manual SQL.

## End a reminder pause manually

```sql
UPDATE mod_md_pause_reminders SET reminders_paused = 0, status = 'resumed'
WHERE invoice_id = <ID>;
```

Reminders for that invoice then follow normal WHMCS rules. (The due date is not changed by this statement.)

## The resume page says "already submitted or expired"

Each resume form carries a one-time token. Reload the invoice page, check the current state (the first submission may have succeeded) and open the resume page again.

## The reminder email failed after resuming

Reminders are resumed. The invoice page shows the error and a **Retry sending reminder** button. Check *Utilities → Logs → Email Log* and your mail configuration before retrying.

## Deactivation was refused

Open *Hosting protection*, resolve every *Error* or *Conflict* entry (see above), run **Release all and restore settings**, then deactivate again. If WHMCS deactivates the module anyway while a service is still unresolved, reactivate the addon, resolve the services, and then deactivate again. Native payment reminders for paused invoices resume as soon as the addon is inactive.

## Admin pages show an error

The page shows a generic message; the cause is written to *Utilities → Logs → Activity Log*. Typical causes: addon tables missing (deactivate and activate again — data is kept), or the administrator role lacks addon access (*System Settings → Addon Modules → Configure → Access Control*).
