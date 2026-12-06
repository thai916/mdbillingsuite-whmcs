# MD Billing Suite — Implementation plan (v0.1.0 Development Preview)

Status: approved by the project owner with the amendments below. This consolidates the approved MD Quick Pay plan (preserved unchanged in the standalone repository) and the MD Pause Reminders v0.1 design.

## Decisions
| Item | Decision |
|---|---|
| Product / module id | MD Billing Suite / `mdbillingsuite_whmcs` · Yak Brains for Monlam Designs · 0.1.0 Development Preview · AGPL-3.0-only |
| Source | `mdbillingsuite_whmcs` source repository (local Git only; no remotes, no pushes) |
| Originals | the standalone MD Pause Reminders repository (tag v0.1) and the standalone MD Quick Pay directory — never modified; their ZIPs untouched |
| Architecture | one addon; `core/` small; two features keep their own repositories/state machines/locks/recovery; **table names unchanged** (no data migration); one new table `mod_md_bsuite_kv` |
| Feature states | `disabled` (default) · `enabled` · `draining` · `inactive` (only when no obligations) |
| Legacy handling | ownership guard + retirement stubs + retire/restore scripts; no legacy URL shim unless links/webhooks were issued (none locally) |
| Official Razorpay module | never modified/forked/replaced/installed locally; notes key `md_qp_invoice_id`, never `whmcs_order_id` |
| Testing | existing suites ported unchanged; new real-WHMCS suites; real admin UI with temporary administrators; tiers reported separately |

## Amendments (owner, 2026-12-06)
1. **Razorpay webhook assumption corrected.** Payment Link payments carry `invoice_id: null`; the official handler's `isset()` guard is therefore not a protection. Fixtures for `invoice_id: null`, empty notes, Quick-Pay-only notes, notes copied from the link; coexistence stays a release blocker; "same payment recorded twice" and "two payments for one invoice" are separate risks.
2. **Complete the database verification before touching anything**; back up; strict ownership of shared tables (hooks, cron, admin, endpoints, webhook, stale hook cache, rollback). A namespace rename alone is not sufficient.
3. **Finish the audit** of reminder suppression, admin controls, access control, QP admin/public/webhook code, lifecycle and tests; do not rewrite the hosting state machine or the payment processor without evidence.
4. **Hosting protection runtime-tested** (API acceptance of `0000-00-00`, native suspension/termination, restoration, ref-counting, conflicts, failures, interruption, recovery); an accepted API call is not proof of native protection.
5. **Real admin UI tests** with temporary administrators, removed afterwards; no passwords in logs/source/reports.
6. **PHP:** use only PHP 8.1.10 / 8.3.36 / 8.4.28 locally; 7.4 static review only; no global PHP/Apache changes.
7. **Legacy URLs:** shim only if the verified state shows links/webhooks to preserve.

## Phases and status
| Phase | Status |
|---|---|
| 1 Investigation, baseline, audit | done (docs/SECURITY-AUDIT.md) |
| 2 Project, shared core, lifecycle, settings | done |
| 3 Pause Reminders port + real-WHMCS tests | done |
| 4 Quick Pay port + all existing tests | done |
| 5 Unified admin, shared hooks, isolation tests | done |
| 6 Handover/migration tests, local cutover, real admin UI | done |
| 7 Packaging, documentation | done — Development Preview |

## Release blockers (unchanged)
Real Razorpay test-mode integration · official-webhook coexistence · cross-module duplicate prevention · WHMCS 9.1.2 runtime · real email delivery · hosting protection on a real server · native automation on 9.1.2 · admin access on 9.1.2 · safe deactivation on 9.1.2 · supported PHP combination · no open critical/high defect. See `PRE-PRODUCTION-CHECKLIST.md`.
