# Deliverables and open items — MD Billing Suite 0.1.0 (Development Preview)

## Artifacts
| Item | Location |
|---|---|
| Source repository (local Git only, no remote) | `D:\Laragon\www\md_billing_suite` |
| Installable ZIP (88 files, 173,265 bytes) | `dist\md_billing_suite-0.1.0-development-preview.zip` (git-ignored; rebuild with `tools\build.php`) |
| SHA-256 | `dd1eb6d80f5c1bff74d2f816bb81594b4c97dce91a1bbb381f7b143d640db420` (reproducible: two builds byte-identical; installed tree verified identical to the archive) |
| Build script / manifest | `tools\build.php`, `tools\manifest.txt` |
| Audit, plan, architecture, migration, shutdown, checklist, limitations, test results | `modules\addons\md_billing_suite\docs\*.md` (shipped) |
| Implementation log, local footprint, this file | `docs\` (not shipped) |
| Raw test outputs of the final runs | `docs\logs\` |
| Backup taken before the local cutover | `D:\Laragon\backups\md_billing_suite\20261206-193549` (outside the repository) |

## Files created (tracked by Git: 195)
* `.gitattributes` — 1 file(s)
* `.gitignore` — 1 file(s)
* `LICENSE` — 1 file(s)
* `README.md` — 1 file(s)
* `docs` — 2 file(s)
* `docs/logs` — 30 file(s)
* `modules/addons` — 88 file(s)
* `tests` — 2 file(s)
* `tests/pause_reminders` — 18 file(s)
* `tests/quick_pay` — 29 file(s)
* `tests/suite` — 4 file(s)
* `tests/ui` — 4 file(s)
* `tools` — 6 file(s)
* `tools/legacy-retire` — 8 file(s)

**Modified:** nothing outside this repository and the local WHMCS items in `LOCAL-FOOTPRINT.md`. The two originals are untouched: the Pause Reminders repository is clean at `9ab7ab0` (tag v0.1), and the Quick Pay directory/ZIP are unchanged (ZIP sha256 `d4f6fb58…c15c4fa`).

## Verification summary (details: `TEST-RESULTS.md`)
Syntax 118 files clean on PHP 8.1.10 and 8.4.28 · static 7.4-floor scan clean · unit 125 (812 assertions) + 68 · WHMCS runtime **293** (217 ported + 76 new) · real admin UI **17** · ZIP-install run identical · Razorpay test-mode, WHMCS 9.1.2, production: **not performed**.

## Unresolved defects
No open P0/P1 code defect. Open P2/P3 items: F-14 (classic invoice URL under the built-in test server), F-15 (dedicated permission for force-restore/accept), F-16 (reminder pauses never auto-expire — documented), F-18 (re-uploaded un-retired standalone addon runs alone and the suite blocks the feature — documented). See `SECURITY-AUDIT.md`.

## Production release blockers (all open)
1. Real Razorpay test-mode Payment Links integration (real payloads vs fixtures).
2. Coexistence with the real official Razorpay webhook (analysis + transcription only so far).
3. Cross-module duplicate prevention / dual-channel payment on real Razorpay.
4. WHMCS 9.1.2 runtime compatibility (and 8.8.0 / 8.13.8 if claimed).
5. Real invoice email delivery (suppression and merge field).
6. Hosting protection and restoration against a real server module.
7. Native suspension/termination automation on 9.1.2 (verified on 8.13.1 only).
8. Admin access controls and refused deactivation on 9.1.2 (verified on 8.13.1 only).
9. A PHP version officially supported by the target WHMCS (runtime evidence is PHP 8.4.28 only; 8.1 has no ionCube loader locally; 7.4/8.3 not run).
10. Production go-live checklist (`PRE-PRODUCTION-CHECKLIST.md`).