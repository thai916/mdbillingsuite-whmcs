# Test results — v0.1.0 Development Preview (after the rename to `mdbillingsuite_whmcs`)

Run 2026-12-06 · Windows 11 · Laragon · **WHMCS 8.13.1** (ionCube) · MySQL 8.0.31 · **PHP 8.4.28** for everything that boots WHMCS (the only local PHP with an ionCube loader) · PHP 8.1.10 for syntax and pure-logic suites · official Razorpay gateway **not installed** · Razorpay **mocked** wherever payments are involved.
**Supported vs. merely working combinations:** WHMCS 8.13.1 + PHP 8.4.28 executed successfully, but it is **not an officially supported WHMCS/PHP combination** (WHMCS 8.13.1 emits PHP 8.4 deprecation notices) and must not be read as a compatibility claim. PHP 8.1.10 could not boot WHMCS (no ionCube loader). No supported WHMCS/PHP runtime combination was available locally.
Reproduce: `powershell -File tests\run-all.ps1` (add `-FromZip` to run the same runtime suites against files extracted from the built ZIP). Tiers are reported **separately and are not added together**.

## Summary by tier

| Tier | What it is | Result |
|---|---|---|
| **PHP syntax** | `php -l` on 118 files (module, tests, tools) | 8.1.10: 0 errors · 8.4.28: 0 errors · 8.3.36: **not runnable** (folder has no `php.exe`) · 7.4: **not run** |
| **Static analysis** | heuristic 7.4-floor scan of the 62 shipped PHP files (`tests/suite/static_check.php`) — not a type checker | 0 findings |
| **Unit** | Pause Reminders suite, fake store/gateway, unchanged | **125 tests / 812 assertions pass** on 8.1.10 and 8.4.28 |
| **Unit + mocked API** | Quick Pay pure logic + Razorpay client against a fake transport, unchanged | **68 / 68** on 8.1.10 and 8.4.28 |
| **WHMCS runtime** (real WHMCS 8.13.1 + MySQL; Razorpay mocked) | see table below | **all pass** (PHP 8.4.28 only) |
| **WHMCS admin UI** (real HTTP login with temporary administrators, PHP built-in server) | `tests/ui/ui01_admin.php` | **17 / 17** |
| **ZIP install** | the same runtime suites against files extracted from the ZIP (an *install* check, not extra coverage) | see "ZIP" below |
| **Razorpay test-mode integration** | real Razorpay API | **NOT PERFORMED** |
| **WHMCS 9.1.2** | | **NOT PERFORMED** |
| **Production verification** | | **NOT PERFORMED** |

## WHMCS runtime suites

| Suite | Tests | Covers |
|---|---|---|
| `quick_pay/r01_lifecycle` | 25 | activation, schema, secrets, deactivation refusal (ported, unchanged) |
| `r02_email_tokens` | 34 | EmailPreSend/merge field via WHMCS dispatcher, tokens, revocation, ownership (ported) |
| `r03_links` | 43 | create/reuse, API errors, test/live isolation, concurrency (6 processes → one link) (ported) |
| `r04_payments` | 51 | verified reconciliation, duplicate webhooks (4 processes → one transaction), crash recovery (ported) |
| `r05_http` | 32 | real HTTP guest page/webhook, production-like instance without doubles (ported) |
| `r06_admin` | 27 | admin page, permissions, invoice panel (ported) |
| `r07_rollback` | 5 | suite files removed → WHMCS still boots; restore → same secrets/URLs (ported) |
| **Quick Pay subtotal** | **217** | **= the standalone 217; all still pass inside the suite** |
| `r08_coexistence` (new) | 18 | notes never carry `whmcs_order_id`; documented payload variants (`invoice_id: null`, empty/QP-only/copied notes, official checkout, unknown link) against a **transcription** of the official handler and against Quick Pay; same-payment-id vs two-payments risks; WHMCS duplicate-transaction-id behaviour |
| `pause_reminders/p01_hosting` (new) | 21 | **UpdateClientProduct and `0000-00-00`, native `AutoSuspensions`/`AutoTerminations`** against protected vs control services, restore exactness, ref-counting through real `InvoicePaid`/`InvoiceCancelled` hooks, conflicts, failed/silent writes, stale applying/restoring repair, deleted service, deactivation prep |
| `p02_concurrency` (new) | 2 | 4 real processes protect/release one service: one original captured, consistent claims, exact restore |
| `suite/s01_integration` (new) | 22 | hooks dispatched by WHMCS, independent feature states, failure isolation both ways, payment while paused/protected, one of two invoices paid, cancel with live link, legacy ownership guard, state transitions, heartbeat warning |
| `suite/s02_migration` (new) | 14 | synthetic standalone data survives upgrade/reactivation (row hashes, secrets fingerprint, issued token, protection restore, ledger), interrupted setup, retire/restore scripts in a temp tree, stale hook cache ⇒ one responder |
| **Runtime total** | **294** (217 ported + 77 new) | |

### Real admin UI (17)
Anonymous visitor; role without addon access (no content, forged POST ignored); limited role (read-only, every change refused server-side); missing/forged CSRF token; state change with a valid token; configuration saved through the real *Configure* form (incl. access list); one composed invoice panel with Copy + WhatsApp on the real (routed) invoice page; pause with hosting protection through the real form; token-less POST refused; foreign service id refused; resume (+ repeated submission) restoring the native override; permanent URL GET creates nothing; revoke needs a token, then 404; **real Deactivate with a live link: WHMCS honoured the refusal**; pre-flight counters; real Deactivate/Activate cycle preserving secrets and states. Temporary administrators, roles, permissions, admin-log rows and the addon access value were removed afterwards.

## Existing coverage comparison

| Original | Original result | In the suite | Changes |
|---|---|---|---|
| Pause Reminders unit | 125 tests / 813 assertions | **125 / 812** (8.1 + 8.4) | one metadata test rewritten (no per-feature `whmcs.json`): −1 assertion; namespace renames; paths. See `tests/TEST-CHANGES.md` in the repository. No assertion weakened. |
| Quick Pay unit + mocked API | 68 | **68** | namespace/constant/path renames only |
| Quick Pay WHMCS runtime | 217 | **217** | module id, namespace, paths; `Fixtures::setSetting('enabled')` now sets the feature state; r01 config-field list and author updated; r05 tree path; r06 panel URL |
| Pause Reminders WHMCS runtime | none (never ran in WHMCS) | 23 | new |

## After the identifier rename (md_billing_suite to mdbillingsuite_whmcs)
The whole matrix above was re-run against the renamed addon (source tree and ZIP install). The only new test is the pre-release-identifier ownership test in `s02_migration`. The earlier unexplained transient `r05` failure did **not** recur in the post-rename runs, but its cause was never established — treat it as an open uncertainty.

## What these results do NOT show
No comprehensive independent security audit was performed. No real Razorpay call, webhook delivery, hosted checkout or settlement; no real email; no real server module; no WHMCS 9.x; no PHP 7.4/8.3 runtime; official Razorpay webhook never executed (transcription only); `cron.php` as a whole and WHMCS's late-fee automation not run; load not tested.

## Notes
* **Flaky results observed during development (test isolation, not product code):** two early ZIP-install runs each showed one transient failure. The `r01` failure ("settings default safely when never saved") was reproduced and traced to the on/off feature state deliberately surviving deactivation; the test now removes the state row before asserting the default, and `setup_activate.php` resets both feature states to the clean-install default before every suite. The `r05` transient failure was never explained: it was not reproduced in 5 isolated reruns and several later full runs, and its failing assertion was not captured. It did not recur after the rename either, but **remains an open uncertainty**.
* The ported admin test `r06` rotates the Quick Pay **webhook** secret on the local installation; the original local secrets were restored from the backup afterwards and verified by SHA-256 fingerprint (the token **signing** secret was never changed).
* Native automation oracle: WHMCS writes `Cron Job: Suspending/Terminating Service - Service ID: N` to the Activity Log; with the no-op test server module the status also changes. The temporary module `modules/servers/mdbstest` and every test client/product/invoice were removed after each run.
* WHMCS 8.13.1 emits PHP 8.4 deprecation notices of its own; the test ini suppresses `E_DEPRECATED`; the suite's code produced no notices/warnings.