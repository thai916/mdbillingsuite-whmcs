# Changes to the ported tests (nothing weakened; no test deleted)

## Pause Reminders unit suite (125 tests)
| File | Change | Why |
|---|---|---|
| all `*Test.php`, `support/*` | namespace `YakBrains\PauseReminders` → `MdBillingSuite\PauseReminders` (also in string literals) | namespace rename |
| `bootstrap.php` | `MD_MODULE_DIR` → `modules/addons/mdbillingsuite_whmcs/features/pause_reminders` | new location |
| `StaticChecksTest::testModuleMetadata` | asserted `whmcs.json` (name/licence/version/author). Now asserts `Support::VERSION`, `Support::MODULE`, `Support::FEATURE` and that no per-feature `whmcs.json` ships | the feature has no separate metadata file in the suite → 5 assertions became 4 (813 → 812 total) |
| `StaticChecksTest`, `SchemaConsistencyTest` | tests directory path `dirname(__DIR__).'/tests'` → `__DIR__` | tests moved one level deeper |
| `index.php` guards | original files copied back into the feature tree | static test requires licence + guard in every PHP file |

## Quick Pay unit + mocked-API suite (68 tests): namespace, constants (`MDQP_*` → `MDBS_*`) and library path only.

## Quick Pay WHMCS runtime suites (217 tests)
Module id `md_quickpay` → `mdbillingsuite_whmcs`; namespace/constant renames; boot loads the suite core and both features; `Fixtures::setSetting('enabled')` now sets the feature state in `mod_md_bsuite_kv`; r01: addon-field list (`enabled` is no longer a field) and author `Yak Brains`, default-off assertion now clears the persisted state row first (state survives deactivation by design); r05: tree path depth; r06: panel URL now `…&amp;feature=quick_pay&amp;invoice=`; `setup_activate.php` resets feature states before each suite. No expectation about money, tokens, locks, recovery or isolation was changed.

## New suites
`pause_reminders/runtime/p01_hosting, p02_concurrency`, `quick_pay/runtime/r08_coexistence` (+ fixtures), `suite/s01_integration, s02_migration, static_check`, `ui/ui01_admin`.