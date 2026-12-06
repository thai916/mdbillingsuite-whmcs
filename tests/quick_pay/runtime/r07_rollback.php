<?php
/**
 * WHMCS RUNTIME: rollback to an installation without MD Quick Pay.
 * Deactivate the addon, REMOVE its files, prove WHMCS still boots/serves, then restore and reactivate.
 */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\Secrets;
use MdBillingSuite\QuickPay\Settings;
use MdBillingSuite\QuickPay\TokenService;
use WHMCS\Database\Capsule;

if (\WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    fwrite(STDERR, "Addon not activated before boot; run tests/run-runtime.ps1\n");
    exit(2);
}

$mod = MDQP_WHMCS_ROOT . '/modules/addons/mdbillingsuite_whmcs';
// same volume as WHMCS: renaming a directory across drives is not supported on Windows
$bak = dirname(MDQP_WHMCS_ROOT) . DIRECTORY_SEPARATOR . 'mdqp_rollback_backup';
$proc = function (string $script): string {
    $p = proc_open([PHP_BINARY, '-c', (string) php_ini_loaded_file(), $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, MDQP_WHMCS_ROOT, array_merge(getenv(), ['MDQP_WHMCS_ROOT' => MDQP_WHMCS_ROOT]));
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($p);
    return $out;
};

Sc::fresh();
$inv = Sc::invoice('100.00');
$token = TokenService::tokenFor($inv, Sc::$clientId);
$secret = Secrets::get('token_secret');
$probe = __DIR__ . '/probe_rollback.php';

group('Rollback to an installation without MD Quick Pay');
t('deactivation succeeds when nothing is in flight', function () {
    // (Sc::fresh() left no links or payments; tokens are deliberately NOT wiped - deactivation never deletes them)
    $r = Fixtures::deactivateAddon();
    eq('success', $r['status'], json_encode($r));
    eq('', (string) \WHMCS\Config\Setting::getValue('AddonModulesHooks'));
});
$removed = false;
t('the module files can be removed', function () use ($mod, $bak, &$removed) {
    if (is_dir($bak)) {
        throw new RuntimeException("stale backup at $bak - restore it manually first");
    }
    ok(rename($mod, $bak));
    $removed = true;
    ok(!is_dir($mod));
});
t('WHMCS boots, its API works and cron/email hooks run cleanly with the module gone', function () use ($proc, $probe) {
    $out = $proc($probe);
    ok(strpos($out, 'WHMCS booted') !== false, $out);
    ok(strpos($out, 'module class loaded: no') !== false, $out);
    ok(strpos($out, 'GetClients: success') !== false, $out);
    ok(strpos($out, 'EmailPreSend responses: []') !== false, $out);
    ok(strpos($out, 'cron hooks ran without error') !== false, $out);
    ok(stripos($out, 'fatal') === false && stripos($out, 'warning') === false, $out);
});
t('the data tables and encrypted secrets are preserved while the files are gone', function () {
    foreach (['kv', 'links', 'payments', 'tokens', 'hits'] as $t) {
        ok(Capsule::schema()->hasTable("mod_md_quickpay_$t"), $t);
    }
    ok(Capsule::table('mod_md_quickpay_kv')->where('k', 'token_secret')->exists());
});
t('restoring the files and re-activating keeps the same secrets and the same permanent URLs', function () use ($mod, $bak, $token, $secret, $inv, &$removed) {
    ok(rename($bak, $mod));
    $removed = false;
    $r = Fixtures::activateAddon();
    eq('success', $r['status'], json_encode($r));
    Secrets::flush();
    eq($secret, Secrets::get('token_secret'));
    eq($token, TokenService::tokenFor($inv, Sc::$clientId));
    ok(TokenService::resolve($token) !== null);
});

if ($removed && is_dir($bak) && !is_dir($mod)) { // never leave the local install without its module
    rename($bak, $mod);
}
if (is_dir($mod) && \WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    Fixtures::activateAddon();                    // always leave the addon activated, as found
}
Fixtures::resetModuleData();
Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->whereNotIn('setting', ['version', 'access'])->delete();
Settings::flush();
finish();
