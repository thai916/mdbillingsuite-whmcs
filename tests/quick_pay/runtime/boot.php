<?php
/**
 * Boots the LOCAL WHMCS in CLI for runtime tests, then loads the module and the test doubles.
 * Test-only: this file is never packaged.
 */

define('MDBS_TESTING', true);
define('MDQP_WHMCS_ROOT', getenv('MDQP_WHMCS_ROOT') ?: 'D:/Laragon/www/whmcs8');

chdir(MDQP_WHMCS_ROOT);
require_once MDQP_WHMCS_ROOT . '/init.php';
require_once MDQP_WHMCS_ROOT . '/includes/gatewayfunctions.php';
require_once MDQP_WHMCS_ROOT . '/includes/invoicefunctions.php';
require_once MDQP_WHMCS_ROOT . '/modules/addons/mdbillingsuite_whmcs/core/bootstrap.php';
MdBillingSuite\Core\Features::load('quick_pay');
MdBillingSuite\Core\Features::load('pause_reminders');
require_once __DIR__ . '/../unit/harness.php';
require_once __DIR__ . '/doubles.php';
require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/helpers.php';
