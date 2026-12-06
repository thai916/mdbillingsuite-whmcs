> Carried over from the standalone MD Quick Pay 0.1.0 and adapted to the suite (module id `mdbillingsuite_whmcs`, feature `quick_pay`). Table names are unchanged.

# Reconciliation

## Pipeline for every payment

```
webhook (signed) ─┐
cron / admin Recheck ─┼─> fetch payment link  ─> fetch payment ─> checks ─> [invoice lock] ─> ledger row ─> decision ─> AddInvoicePayment
missed-webhook recovery ┘        (Razorpay API)     (Razorpay API)
```

Checks before anything is written: link id and amount match our record · payment `status = captured` ·
payment `order_id` equals the link's order · amount is an integer > 0 · currency is INR · key environment equals the
environment the link was created in. Anything that fails is ignored (not ours / not captured) or kept for review.

## What is written to WHMCS

Only `localAPI('AddInvoicePayment')` with: invoice id · **Razorpay payment id as transaction id** · gateway `razorpay` ·
**actual captured amount** · **actual Razorpay fee** (`payment.fee`, which Razorpay reports including GST; `0.00` when absent or implausible) ·
**actual capture time** (`Y-m-d H:i:s`). WHMCS then performs its normal status change, confirmation email, renewals,
provisioning and unsuspension. No table is edited directly and no refund is ever issued.

## Decision table (`PaymentDecision`)

| Situation at settlement time | Result |
|---|---|
| Captured, within balance, equals the link amount, invoice unpaid, same owner, INR, environment matches | **apply** → ledger `applied` |
| Captured amount **lower** than the balance (e.g. a late fee was added after the link) | apply the captured amount; invoice stays unpaid for the rest |
| Captured amount **higher** than the balance (credit/payment applied meanwhile) | **needs_review** — overpayment kept, not booked |
| Invoice already Paid / Cancelled / Refunded / Draft / deleted / moved to another client / not INR | **needs_review** |
| Captured amount ≠ the link amount (unexpected partial payment) | **needs_review** |
| A WHMCS transaction with this id already exists **for the same invoice and amount** | `applied_externally` (or `applied` if we had already started applying: crash recovery) |
| A WHMCS transaction with this id exists but invoice **or** amount differ | **needs_review** (never assumed to be "ours") |
| Test-mode payment, test keys active, sandbox switch off | `test_recorded` — accounting untouched |
| Test-mode payment, sandbox switch on | apply (sandbox installs only) |
| Payment from one environment while the other's keys are active | ignored by the webhook / `needs_review` |

Observed WHMCS behaviour that motivates `needs_review`: recording a payment on an already-paid invoice silently becomes
**client credit**, and `AddInvoicePayment` does **not** refuse a duplicate transaction id. MD Quick Pay therefore never calls it
for those cases and never relies on WHMCS for duplicate protection.

## Idempotency and concurrency

* `mod_md_quickpay_payments.rzp_payment_id` is UNIQUE; terminal ledger states are sticky (`applied`, `applied_externally`,
  `test_recorded`, `resolved`, `needs_review`) so repeated webhooks and cron passes do nothing.
* Everything for one invoice runs under `GET_LOCK('invoice:<id>')` (nested calls in one process are re-entrant).
* Out-of-order events are harmless because state is always re-read from Razorpay; a `paid` link is never downgraded by a late
  `cancelled`/`expired`, and a `paid` event after we queued a cancel is still booked.

## Crash recovery

The ledger row is created (`processing`) **before** WHMCS is touched. `apply_started_at` is set just before the API call.
If the process dies:

* before the call → recovery books it once;
* after the call but before the ledger update → recovery finds the matching WHMCS transaction (invoice + amount) and marks it
  `applied` **without** booking again;
* after the transaction exists but WHMCS never marked the invoice Paid → `needs_review` ("recorded but invoice not Paid").

Recovery runs from the cron pass (rows `processing` for > 5 minutes) and also whenever the link is refreshed.

## Handling items in "Payments needing attention"

1. Open the invoice and the payment in the Razorpay dashboard (payment id shown).
2. Decide: book it manually (WHMCS *Add Payment* using the Razorpay payment id as transaction id, or add client credit),
   or refund in the Razorpay dashboard.
3. Back in MD Quick Pay click **Mark resolved** and write what you did. (Use **Retry** only for rows that were wrongly flagged and
   have no WHMCS transaction yet; Retry never re-books an existing transaction.)

Deactivation is refused while any item is unresolved.

## Cron

`AfterCronJob` runs a bounded pass (10 items / 15 s) with reserved quotas — cancellations 40 %, uncertain creates 20 %,
orphan checks, interrupted payments 20 % — and gives the remainder to routine live-link checks (exponential backoff
10 min → 30 min → 2 h → 6 h → 24 h). Terminal links are never fetched again. Live links are also cross-checked against their
invoice, so a missed hook cannot leave a stale link payable indefinitely. `DailyCronJob` purges old rate-limit rows.
