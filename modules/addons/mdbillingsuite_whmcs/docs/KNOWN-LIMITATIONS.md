# Known limitations and unverified items (v0.1.0 Development Preview)

## Not verified — each is a release blocker unless stated
| # | Item | Status |
|---|---|---|
| 1 | **Real Razorpay test-mode Payment Links integration** | **Not performed.** Request/response shapes come from public documentation + a mock. Unverified: `order_id` present on the link, `payments[]` population, `GET /payment_links?reference_id=`, `GET /orders/{id}/payments`, fee semantics, real webhook payloads. Quick Pay fails safe (books nothing it cannot associate). |
| 2 | **Coexistence with the official razorpay-whmcs webhook** | **Not verified.** The official module was not installed or executed. Analysis of its source (GitHub master, `razorpay-webhook.php`): it reacts to `order.paid` only; its `invoice_id` guard uses `isset()`, which is **false for the documented `payment.invoice_id: null`**, so it is **not** a protection; the actual barrier is that it reads `order.notes.whmcs_order_id` (absent from every Quick Pay order, which carries only `md_qp_invoice_id`) and stops in WHMCS `checkCbInvoiceID`. Whether Razorpay copies Payment Link notes onto the order, and the exact real `order.paid` payload for a Payment Link payment, are unverified. Fixtures in `tests/quick_pay/fixtures/razorpay` are hand-built. |
| 3 | **Two separate captured payments for one invoice** (e.g. official checkout + Quick Pay link) | By design cannot be prevented from this side (the official module takes no lock). The second payment is preserved and flagged, never booked silently, never refunded automatically (tested). WHMCS `AddInvoicePayment` itself records a duplicate transaction id twice (tested), so the same-payment-id exclusion rests on the ledger + `checkCbTransID`. |
| 4 | **WHMCS 9.1.2** | Not tested. No compatibility claim. WHMCS 8.8.0 and 8.13.8 not tested either. |
| 5 | **Real email delivery** | Not exercised (local `MailType=mail`, no MTA). Hook output and Smarty rendering were verified; sending a real invoice email is a checklist item. |
| 6 | **Real hosting server / provisioning** | Never touched. Native suspension/termination automation was exercised with a no-op **test server module** (`mdbstest`, installed temporarily, removed) — real WHMCS cron code, real `tblhosting` rows, but no server. |
| 7 | **WHMCS 9.x honouring a refused deactivation**, and the routed invoice page hook | Verified on 8.13.1 only. |
| 8 | PHP | Runtime tests ran on **PHP 8.4.28 only** (the only local PHP with an ionCube loader for WHMCS). PHP 8.4 produces WHMCS 8.13.1 deprecation notices, so it may not be an officially supported pairing. PHP 8.1.10 ran syntax checks and the pure-logic suites (not WHMCS). PHP 8.3.36 is not usable locally (its folder has no php.exe). **PHP 7.4 was not run**; only a heuristic static scan (`tests/suite/static_check.php`). |
| 9 | WHMCS late-fee automation, `cron.php` as a whole | Individual cron tasks (`AutoSuspensions`, `AutoTerminations`) were run; the full cron and `AddLateFees` were not. |
| 10 | **Independent security audit** | Not performed (deliberately skipped for 0.1.0). Only the developer's own review exists (`SECURITY-AUDIT.md`). |
| 11 | Unexplained transient test failure | One transient `r05` failure was seen once during development and never reproduced or explained. |
05 failure was seen once during development and never reproduced or explained. |
| 12 | Supported WHMCS/PHP pairing | The runtime evidence (WHMCS 8.13.1 + PHP 8.4.28) is **not** an officially supported pairing. |

## Behaviour to know
* **No automatic expiry of a reminder pause.** A pause ends when an administrator resumes it (or the invoice is paid/cancelled/refunded/deleted). Only **hosting protection** has a scheduled release date (applied after a resume) — enforced by the daily cron.
* While a feature is `disabled`/`draining`, reminders that were *already paused* stay suppressed (nothing is silently abandoned). Make it `inactive` (after resuming them) to stop suppression.
* WHMCS silently turns an **invalid** `overidesuspenduntil` into `0000-00-00` = *indefinite* protection (verified). The module only ever sends validated dates and verifies every write by reading the service back.
* Protection relies on WHMCS honouring *Override Auto-Suspend* for both suspension **and** termination — verified on 8.13.1 (both were skipped for protected services, executed for controls).
* Quick Pay: INR only, full outstanding balance only, no automatic refunds, no return page, Razorpay's own customer notifications disabled; behind a proxy/CDN choose the right *Visitor IP source* or all visitors share one rate-limit bucket.
* On 8.13.1 the classic `invoices.php?action=edit&id=…` links used in the suite's admin tables returned "Invoice ID Not Found" for test invoices under the PHP built-in test server although WHMCS's own invoice list emits the same link; cause not established (not the addon). The routed page `index.php?rp=/admin/billing/invoice/{id}` works and carries the suite panel.
* Hosting force-restore / accept-current require only *Manage Invoice*; tightening to a dedicated permission is a recommended hardening.
* Emergency rotation of the Quick Pay *signing* secret has no button (it invalidates every issued URL).
* WHMCS tables here are InnoDB but production may be MyISAM: crash safety rests on the ledger-first design, not on database transactions.
