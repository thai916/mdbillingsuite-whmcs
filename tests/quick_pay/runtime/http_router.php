<?php
/**
 * Router for PHP's built-in server in the MOCKED test instance only (tests/ are never packaged).
 * It loads WHMCS + the module, installs the test doubles, then runs the REAL pay.php / webhook.php.
 * Configuration comes from a JSON file named by the MDQP_ROUTER_CFG environment variable, which only
 * the test process can set. The production-like instance does not use this router at all.
 */

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (!preg_match('#^/modules/addons/mdbillingsuite_whmcs/(pay|webhook)\.php$#', $path, $m)) {
    return false;
}
$root = getenv('MDQP_WHMCS_ROOT') ?: 'D:/Laragon/www/whmcs8';
chdir($root);
define('MDBS_TESTING', true);
$lvl = ob_get_level();
ob_start(); // WHMCS boot noise (deprecations under E_ALL) must not leak into the response
require_once $root . '/init.php';
require_once $root . '/modules/addons/mdbillingsuite_whmcs/core/bootstrap.php';
MdBillingSuite\Core\Features::load('quick_pay');
require_once __DIR__ . '/doubles.php';
while (ob_get_level() > $lvl) {
    ob_end_clean();
}

$cfg = json_decode((string) file_get_contents((string) getenv('MDQP_ROUTER_CFG')), true) ?: [];
$gw = new MockGatewayConfig();
$gw->env = $cfg['env'] ?? 'live';
$gw->active = $cfg['active'] ?? true;
$rzp = new MockRazorpay();
$rzp->stateFile = $cfg['state'] ?? null;
$rzp->unreachable = (int) ($cfg['unreachable'] ?? 0);
MdBillingSuite\QuickPay\Services::override('gatewayConfig', $gw);
MdBillingSuite\QuickPay\Services::override('transport', $rzp);

require $root . '/modules/addons/mdbillingsuite_whmcs/' . $m[1] . '.php';
return true;
