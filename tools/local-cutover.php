<?php
/**
 * LOCAL cutover helper (dev tool, not packaged). Boots the local WHMCS in CLI and performs ONE step:
 *   php tools/local-cutover.php verify-legacy      - read-only: obligations of the standalone addons
 *   php tools/local-cutover.php deactivate-legacy [module] - emulates admin "Deactivate" for md_quickpay (default), pause_reminders or the pre-release id md_billing_suite (honours its refusal)
 *   php tools/local-cutover.php activate-suite     - emulates admin "Activate" for mdbillingsuite_whmcs
 * Admin activation through the real WHMCS UI is exercised separately (tests/ui).
 */
$step = $argv[1] ?? '';
$root = getenv('MDBS_WHMCS_ROOT') ?: 'D:/Laragon/www/whmcs8';
chdir($root);
ob_start();
require_once $root . '/init.php';
ob_end_clean();
use WHMCS\Database\Capsule;

function out($m) { echo $m, "\n"; }
function count_t($t) { return Capsule::schema()->hasTable($t) ? (int) Capsule::table($t)->count() : -1; }

if ($step === 'verify-legacy') {
    foreach (['mod_md_quickpay_links', 'mod_md_quickpay_payments', 'mod_md_quickpay_tokens', 'mod_md_quickpay_hits', 'mod_md_quickpay_kv',
              'mod_md_pause_reminders', 'mod_md_pause_reminder_services', 'mod_md_pause_service_state', 'mod_md_pause_reminder_logs', 'mod_md_bsuite_kv'] as $t) {
        out(str_pad($t, 34) . count_t($t));
    }
    out('registered addons: ' . implode(',', Capsule::table('tbladdonmodules')->distinct()->pluck('module')->all()));
    exit(0);
}
$module = $step === 'deactivate-legacy' ? ($argv[2] ?? 'md_quickpay') : 'mdbillingsuite_whmcs';
if (!in_array($module, ['md_quickpay', 'pause_reminders', 'md_billing_suite', 'mdbillingsuite_whmcs'], true)) {
    exit(64);
}
$a = new \WHMCS\Module\Addon();
if (!$a->load($module)) {
    out("cannot load $module");
    exit(2);
}
if ($step === 'deactivate-legacy') {
    foreach (['mod_md_quickpay_links', 'mod_md_quickpay_payments', 'mod_md_quickpay_tokens'] as $t) {
        if (count_t($t) !== 0) {
            out("REFUSED: $t is not empty - not a trivial cutover");
            exit(3);
        }
    }
    $res = $a->call('deactivate');
    out('legacy deactivate: ' . json_encode($res));
    if (($res['status'] ?? '') === 'success') {
        Capsule::table('tbladdonmodules')->where('module', $module)->delete();
        \WHMCS\Config\Setting::setValue('ActiveAddonModules', '');
        \WHMCS\Config\Setting::setValue('AddonModulesHooks', '');
    }
    exit(($res['status'] ?? '') === 'success' ? 0 : 1);
}
if ($step === 'activate-suite') {
    $res = $a->call('activate');
    out('suite activate: ' . json_encode($res));
    if (($res['status'] ?? '') === 'success') {
        if (!Capsule::table('tbladdonmodules')->where('module', $module)->where('setting', 'version')->exists()) {
            $a->activate();
        }
        \WHMCS\Config\Setting::setValue('ActiveAddonModules', $module);
        \WHMCS\Config\Setting::setValue('AddonModulesHooks', $module);
    }
    exit(($res['status'] ?? '') === 'success' ? 0 : 1);
}
out('unknown step');
exit(64);