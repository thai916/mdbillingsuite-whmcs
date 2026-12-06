<?php
/**
 * Boots the LOCAL WHMCS in CLI for Pause Reminders runtime tests (real WHMCS + MySQL).
 * Test-only: never packaged.
 */
define('MDBS_TESTING', true);
define('MDBS_WHMCS_ROOT', getenv('MDBS_WHMCS_ROOT') ?: 'D:/Laragon/www/whmcs8');

chdir(MDBS_WHMCS_ROOT);
ob_start();
require_once MDBS_WHMCS_ROOT . '/init.php';
require_once MDBS_WHMCS_ROOT . '/includes/gatewayfunctions.php';
require_once MDBS_WHMCS_ROOT . '/includes/invoicefunctions.php';
ob_end_clean();
require_once MDBS_WHMCS_ROOT . '/modules/addons/mdbillingsuite_whmcs/core/bootstrap.php';
MdBillingSuite\Core\Features::load('pause_reminders');
MdBillingSuite\Core\Features::load('quick_pay');
require_once dirname(__DIR__, 2) . '/quick_pay/unit/harness.php';
require_once __DIR__ . '/fixtures.php';