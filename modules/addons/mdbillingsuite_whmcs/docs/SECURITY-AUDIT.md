# Development security review — MD Billing Suite 0.1.0 (Development Preview)

> **Important:** this is the **development-time review** performed by the developer while consolidating the code. It is **not** a comprehensive independent security audit — that audit was deliberately skipped for the 0.1.0 Development Preview and remains outstanding. Nothing here should be read as an assurance of security.

Scope: both source projects (MD Pause Reminders v0.1 @ `9ab7ab0`, MD Quick Pay v0.1.0, ZIP sha256 `d4f6fb58…c15c4fa` re-computed) and the consolidated code. Method: line-by-line reading of the files listed below, runtime verification against WHMCS 8.13.1 where WHMCS itself is the oracle (WHMCS core is ionCube-encoded and cannot be read), and regression tests. **Severity:** P0 critical · P1 high · P2 medium · P3 low. **Evidence status:** *Confirmed* (reproduced/read), *Suspected*, *Unverified* (assumption not testable here).

**Files reviewed in full:** PR `pause_reminders.php`, `hooks.php`, `HookHandlers`, `EmailGuard`, `WhmcsGateway`, `HostingProtectionManager`, `CapsuleStore`, `Schema`, `Container`, `Lang`, `View`, `AdminController` (POST handling, routing), `ReminderManager` (savePause, cleanup, reconcile), templates (output escaping pattern); QP `md_quickpay.php`, `hooks.php`, `HookHandlers`, `Endpoints` (pay + webhook), `Security`, `Decision` (eligibility + payment decision), `Invoices`, `Payments`, `Settings`/`Secrets`/`Urls`/`Schema`, `Support`, `AdminUi` (actions + permissions), `Cron` (head), `Links` (invariants, statuses); official `razorpay-webhook.php` and `rzpordermapping.php` (read-only, GitHub master). **Read less closely:** `Money`, `Razorpay` client internals, `Links` lifecycle bodies, `Cron` bodies, remainder of `ReminderManager::resume/retryEmail` — covered by their original unit/runtime suites (re-run, all passing) rather than re-reviewed line by line.

**Result: no P0 and no P1 defect remains open in the code. Open items are verification gaps (release blockers, docs/KNOWN-LIMITATIONS.md) and P2/P3 hardening notes.**

---

### F-01 · P1 · Consolidation · *Confirmed* · **Resolved**
* **File:** ported `features/*/lib` (formerly `MdQuickPay\*`, `YakBrains\PauseReminders\*`).
* **Description/evidence:** a straight port would redeclare the standalone classes and constants if the standalone addon were also active (WHMCS loads every active addon's `hooks.php`), and every hook would double-fire (two `EmailPreSend`, two cron runs, two writers on the same tables).
* **Impact:** fatal error on every request, or two code bases processing the same payment/protection.
* **Fix:** namespaces and guard constants renamed; `core/Legacy.php` blocks a feature while the standalone addon is active (hooks, cron, endpoints, admin, enabling, activation); retirement stubs (`tools/legacy-retire`) register no hooks, answer 410, refuse activation; identical advisory-lock names.
* **Verification:** runtime `s01` (legacy ownership guard, 3 tests) and `s02` (stub detection, stale hook cache with `AddonModulesHooks="md_quickpay,mdbillingsuite_whmcs"` ⇒ exactly one responder, retire/restore scripts). **Regression tests:** same. **Status:** resolved.

### F-02 · P1 · Pause Reminders · *Unverified → Verified* · **Closed on 8.13.1**
* **Description:** indefinite protection relies on `UpdateClientProduct` accepting `overidesuspenduntil=0000-00-00` and native automation honouring it.
* **Evidence:** `p01_hosting` on real WHMCS 8.13.1: API accepts and stores `0000-00-00`; the real `AutoSuspensions` task did **not** attempt to suspend a protected overdue service, did for the control, for a past-dated override and after release; the real `AutoTerminations` task (AutoTermination enabled only inside the test) skipped the protected service and terminated the control. Both through a no-op test server module.
* **Residual:** not verified on 9.1.2 or with a real server module (checklist C). **Status:** verified (8.13.1).

### F-02b · P2 · Pause Reminders / WHMCS · *Confirmed* · **Mitigated**
* **Evidence:** `UpdateClientProduct` with `overidesuspenduntil=garbage` returns `success` and stores `0000-00-00` — i.e. an invalid date silently becomes **indefinite** protection.
* **Impact:** a malformed date could permanently protect a service.
* **Existing mitigation:** the module only sends dates it read back from WHMCS or validated, and verifies every write by re-reading the service (`HostingProtectionManager`), rolling back on mismatch. **Tests:** `p01` (garbage probe, restore of dated originals, silent no-op detection). **Status:** mitigated; keep the read-back verification.

### F-03 · P1 · Both · *Unverified → Verified on 8.13.1*
* **Evidence:** real *Setup ▸ Addon Modules ▸ Deactivate* with a live link: WHMCS kept the addon active and displayed the module's refusal; with obligations resolved it deactivated, tables/secrets preserved, and *Activate* restored the same secrets and states (`ui01`). **Residual:** 9.1.2 unverified (checklist B). The Settings page shows the same counters as a pre-flight.

### F-04 · P2 · Pause Reminders · *Confirmed* · **Mitigated**
* Scheduled releases, stale-state repair and restoration retries run only from the WHMCS daily cron; if the cron stops, protection can last indefinitely. **Fix:** Overview warns when the cron heartbeat is older than 36 h while obligations exist (`s01`). Tests: `s01`.

### F-05 · P2 · Pause Reminders · *Confirmed* · **Resolved**
* Original access check = addon role list only; any role with addon access could pause invoices/protect services. **Fix:** every POST additionally requires *Manage Invoice*; feature states/secrets require *Configure Addon Modules*; token required. **Verified:** real logins with full / limited / no-access roles (`ui01`): limited role can read, every change refused server-side; no-access role sees nothing; forged/missing token changes nothing; foreign service id refused (no IDOR).

### F-06 · P2 · Pause Reminders · *Confirmed (design review)*
* The hosting state machine is conservative: original saved before write, every write read back, manual changes during protection ⇒ `conflict` and never overwritten, force/accept need an explicit action. **No defect found; not rewritten.** Runtime-verified: first/second claim, ref-counting through real `InvoicePaid`/`InvoiceCancelled` hooks, conflict, failed apply, silent no-op, failed restore + retry, stale restoring/applying repair, deleted service, deactivation preparation, 4-process race (`p01`, `p02`).

### F-07 · P2 · Pause Reminders · *Confirmed* · **Resolved**
* The 125 original tests use a fake store/gateway; assertion counts are not runtime evidence. **Fix:** 21 + 2 real-WHMCS tests added (above). Original suite kept unchanged except one metadata test (docs/TEST-CHANGES.md).

### F-08 · P2 · Email · *Confirmed* · **Verified**
* Combined handling: only an exact reminder template of a paused invoice is aborted; creation/confirmation emails and unrelated invoices are not; non-invoice templates with a colliding numeric `relid` are not; an aborted email does no Quick Pay work; an exception in either feature leaves the email sent and the other feature working (`s01`, 9 tests).

### F-09 · P1 (release blocker) · Quick Pay × official gateway · *Unverified* · **Open**
* **Correction of the first analysis:** the official handler's `isset(payload.payment.entity.invoice_id)` guard does **not** shield Payment Link payments (documented `invoice_id: null` ⇒ `isset()` false). The barrier is `order.notes.whmcs_order_id`, which Quick Pay never sets; the official code reads it unguarded and WHMCS `checkCbInvoiceID` stops. Verified only by a *transcription* of the official logic run against the fixtures (`r08`), never by executing the official module. Quick Pay itself ignores `order.paid` and any event without our link id.
* **Two different risks (tested):** *same payment id seen by two writers* — Quick Pay never double-books (matching existing transaction ⇒ `applied_externally`, mismatching ⇒ `needs_review`); *two separate captures for one invoice* — kept for review, nothing booked, nothing refunded. WHMCS itself accepts a duplicate transaction id (tested), so exclusion between two writers rests on the ledger and `checkCbTransID`; a theoretical TOCTOU window exists only if the official handler ever acts on a Quick Pay payment.
* **Status:** open — real test-mode coexistence run required.

### F-10 · P2/P3 · Quick Pay · *Confirmed (read)* — public endpoints, webhook, payment processor
* No P0/P1 found. Observed correct: constant-time signature check over the raw body before any state change; ledger row written before booking; independent API verification of status/captured/order association/amount/currency; decimal-safe paise arithmetic; per-invoice lock; one live link invariant; POST + stateless HMAC CSRF before any Razorpay write, GET/HEAD create nothing; redirect only to https `rzp.io`/`*.razorpay.com`; no-store/no-referrer/CSP/`X-Frame-Options`; identical 404 for unknown/revoked/mismatched tokens; test/live isolation; rate limiting.
* **P3 notes:** the guest CSP has no `form-action` (harmless, same-origin POST); default rate-limit bucket is `REMOTE_ADDR` (shared behind a proxy — documented); the webhook secret is revealable by anyone with *Configure Addon Modules* (by design, logged).

### F-11 · P2 · Compatibility · *Unverified*
* Floor PHP 7.4 (typed properties; no `match`/nullsafe/union types — heuristic scan clean). Runtime evidence only for PHP 8.4.28 + WHMCS 8.13.1; PHP 8.1.10 ran syntax and pure-logic suites; no 7.4/8.3 runtime. WHMCS 8.8.0/8.13.8/9.1.2 not tested.

### F-12 · P3 · Docs · *Confirmed* — hosting protection stays labelled EXPERIMENTAL and off by default.

### F-13 · P2 · Admin UI · *Confirmed* · **Mitigated**
* WHMCS 8.13.1's routed invoice page does not dispatch `AdminInvoicesControlsOutput` (probe hook on the real page). **Fix:** panel also emitted via `AdminAreaFooterOutput` (never both). **Verified** on the real page (`ui01`: exactly one panel, URL, Copy, WhatsApp, no secrets). 9.1.2 unverified.

### F-14 · P3 · Admin UI · *Unverified*
* Admin tables link invoices via `invoices.php?action=edit&id=…`; on 8.13.1 under the built-in test server this classic URL returned "Invoice ID Not Found" (WHMCS's own list emits the same link). Cause not established. Consider the routed URL for 8.13+.

### F-15 · P3 · Pause Reminders · *Confirmed* — *force restore / accept current / prepare for deactivation* need only *Manage Invoice*. Recommend a dedicated permission.

### F-16 · P2 · Pause Reminders · *Confirmed* · **Documented**
* A reminder pause never expires by itself (only hosting protection has a scheduled release). Documented in KNOWN-LIMITATIONS.

### F-17 · P3 · Core · *Confirmed* · **Fixed**
* `Features::setState(enabled)` returned "No change" before the legacy-conflict check when already enabled. Found by `s01`; fixed.

### F-18 · P2 · Core · *Confirmed* · **Accepted, documented**
* If someone re-uploads the original standalone files **and activates them**, the standalone addon runs (single owner) while the suite blocks that feature and says why. Shared invoice-lock names prevent overlap; the retirement stubs/instructions are the control.

### F-19 · P3 · Build · *Confirmed*
* Test seams exist in production code (`Services::override` needs `MDBS_TESTING`; `core/Legacy.php` honours `MDBS_LEGACY_DIR` only when `MDBS_TESTING` is defined). The build refuses the constant anywhere else, refuses test doubles, credentials, local paths, CR characters and anything outside the manifest.

### Not audited as findings (honest gaps)
Real Razorpay behaviour; WHMCS 9.x; real mail; real provisioning; load/performance; the full `cron.php`.