# Pre-production verification checklist

MD Billing Suite **must not** be called production-ready until every item is done and recorded. **(BLOCKER)** items block release. Do this on a staging copy of the production WHMCS **9.1.2** with the **official Razorpay module** in **test mode**.

## A. Environment
- [ ] Same WHMCS (9.1.2), PHP and MySQL/MariaDB as production; `curl`, `openssl`, `json`, `hash` loaded in the **web** PHP; System URL `https://…`; "Allow http:// System URL" **off**.
- [ ] WHMCS cron runs (every 5 min recommended); Overview shows a fresh heartbeat after the daily cron.
- [ ] Files and database backed up; tables `mod_md_*` and `tbladdonmodules` dumped.
- [ ] **(BLOCKER)** Official PHP/WHMCS support matrix for 9.1.2 re-read; suite run on a **supported** PHP version for that WHMCS (the local runtime evidence is PHP 8.4.28 + WHMCS 8.13.1 only).

## B. Activation and access (real admin UI)
- [ ] **(BLOCKER)** Activate through *Addon Modules*; both features `disabled`; grant roles; test with a limited role (no *Manage Invoice*): pages readable, every change refused.
- [ ] **(BLOCKER)** With a live link / protected service try *Deactivate*: confirm WHMCS 9.1.2 honours the refusal (8.13.1 does).
- [ ] After a version bump confirm WHMCS runs `mdbillingsuite_whmcs_upgrade()`.
- [ ] Confirm the invoice panel appears on the 9.1.2 invoice page (via `AdminInvoicesControlsOutput` or the footer fallback).

## C. Pause Reminders
- [ ] **(BLOCKER)** Real reminder email suppressed for a paused invoice and delivered after resume (real mail transport); other invoices/templates unaffected.
- [ ] **(BLOCKER)** Hosting protection on a **staging service with a real server module**: protect → WHMCS cron does not suspend/terminate → release → original settings restored; manual change during protection → *conflict*, nothing overwritten.
- [ ] **(BLOCKER)** Native suspension and termination automation on 9.1.2 skips a protected service (8.13.1: verified).
- [ ] Failed restoration retried (daily cron), *Prepare for deactivation* leaves nothing unresolved.

## D. Quick Pay — Razorpay TEST mode (public HTTPS URL for the webhook)
- [ ] Webhook created (URL + secret from the Quick Pay page; `payment_link.paid|cancelled|expired`). *Allow TEST keys* and *Apply test payments* **on — staging only**.
- [ ] **(BLOCKER)** Real unpaid test invoice → email URL → confirmation page → Razorpay hosted page → pay with a **test** card/UPI → invoice Paid, one `tblaccounts` row, ledger `applied`.
- [ ] **(BLOCKER)** Capture the **real** `payment_link.paid` and `order.paid` payloads and compare with `tests/quick_pay/fixtures/razorpay`; confirm the real API responses contain `order_id`, `payments[]`, `short_url`, `GET …?reference_id=`, `GET /orders/{id}/payments`, `fee`, `created_at`.
- [ ] **(BLOCKER) Coexistence:** with the official webhook **enabled and subscribed to `order.paid`**, pay a Quick Pay link. Prove exactly **one** `tblaccounts` row, read the official module's gateway-log entry (expected: ignored / "Invoice ID Not Found"), no duplicate emails. Check whether Razorpay copies link notes to the order. Then pay the *same* invoice through normal checkout; paths unchanged. If the official module can book a payment-link payment, **stop and document — never edit its files.**
- [ ] **(BLOCKER)** Cross-module duplicate prevention: pay one invoice via both channels; second payment ends in *needs attention*, nothing booked twice, nothing auto-refunded.
- [ ] Failed/abandoned payment, expired link, repeated reminders, amount change/credit/late fee, webhook deliberately broken then **cron recovery**, secret rotation.

## E. Safe deactivation and recovery
- [ ] **(BLOCKER)** Run `SAFE-SHUTDOWN.md` end to end on staging for each feature and for the suite; rollback to the standalone addon with `restore-legacy.ps1` (if standalone addons exist).

## F. Go-live
- [ ] Fresh activation; TEST keys off; HTTPS only; live webhook created separately; one real low-value live invoice end to end; watch *Payments needing attention* and the Activity Log for a week.

Record date, versions, results and verifier before changing the label from *Development Preview*.