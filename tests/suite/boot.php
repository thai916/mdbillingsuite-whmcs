<?php
/** Boot for combined (suite-level) runtime tests: real WHMCS + MySQL, mocked Razorpay, real Pause Reminders. Test-only. */
define('MDBS_WHMCS_ROOT', getenv('MDBS_WHMCS_ROOT') ?: 'D:/Laragon/www/whmcs8');
define('MDQP_WHMCS_ROOT', MDBS_WHMCS_ROOT);
define('MDBS_LEGACY_DIR', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mdbs_legacy_sim'); // test seam: simulated "addons" directory for legacy detection
if (!is_dir(MDBS_LEGACY_DIR)) {
    mkdir(MDBS_LEGACY_DIR, 0777, true);
}
require_once dirname(__DIR__) . '/quick_pay/runtime/boot.php';          // defines MDBS_TESTING, boots WHMCS, loads both features + QP doubles/fixtures/helpers
require_once dirname(__DIR__) . '/pause_reminders/runtime/fixtures.php';