# md-billing-suite (source repository)

**MD Billing Suite 0.1.0 — Development Preview** · Yak Brains for Monlam Designs · AGPL-3.0-only
Consolidation of MD Pause Reminders v0.1 and MD Quick Pay v0.1.0 into one WHMCS addon. The shipped addon is `modules/addons/md_billing_suite/` (its own README/CHANGELOG/docs live there). This repository additionally holds tests, tooling and project documentation that are **not** packaged.

```
modules/addons/md_billing_suite/   the addon (what ships)
tests/                             pause_reminders/ quick_pay/ suite/ ui/ + run-all.ps1  (never packaged)
tools/                             build.php + manifest.txt, deploy/cutover/retire/restore scripts, legacy-retire stubs
docs/                              IMPLEMENTATION-LOG, LOCAL-FOOTPRINT, DELIVERABLES, logs/
dist/                              built ZIP + .sha256 (git-ignored)
```

## Everyday commands (Windows, Laragon; none changes global PHP/Apache configuration)

| Task | Command |
|---|---|
| Build + reproducibility check | `php -c <ini with zip,mbstring> tools\build.php --verify` (add `--update-manifest` after adding/removing shipped files) |
| Deploy the source tree into the local WHMCS | `powershell -File tools\deploy-local.ps1` |
| Run every test tier | `powershell -File tests\run-all.ps1` (`-FromZip` installs from the built ZIP first; `-SkipUi` skips the real-UI run) |
| Real admin UI tests only | `powershell -File tests\ui\run-ui.ps1` (creates and removes temporary administrators) |
| Retire / restore a standalone addon | `tools\retire-legacy.ps1`, `tools\restore-legacy.ps1` (see the addon's `docs/MIGRATION.md`) |

The runtime tests need the **local** WHMCS (`D:\Laragon\www\whmcs8`, 8.13.1, ionCube) and its MySQL. They never contact Razorpay or any production system.

Status, evidence and blockers: `modules/addons/md_billing_suite/docs/TEST-RESULTS.md`, `…/SECURITY-AUDIT.md`, `…/KNOWN-LIMITATIONS.md`, `docs/DELIVERABLES.md`.