<?php
/**
 * WHMCS RUNTIME: handover from the standalone addons (synthetic records), upgrade, interrupted setup, rollback, retirement stubs.
 * The standalone addons share their table names with the suite, so "migration" is ownership transfer, not data copying.
 */
require __DIR__ . '/boot.php';

use MdBillingSuite\Core\Features;
use MdBillingSuite\Core\Kv;
use MdBillingSuite\Core\Legacy;
use MdBillingSuite\Core\Lifecycle;
use MdBillingSuite\QuickPay\Secrets;
use MdBillingSuite\QuickPay\TokenService;
use WHMCS\Database\Capsule;

if (\WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    fwrite(STDERR, "Suite not activated before boot\n");
    exit(2);
}
$repo = dirname(__DIR__, 2);
$legacySrc = 'D:/Laragon/www/md_quickpay/modules/addons/md_quickpay';       // original standalone source (read-only)
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mdbs_mig_' . bin2hex(random_bytes(3));
mkdir($tmp . '/whmcs/modules/addons', 0777, true);
$snapshot = function (): array {
    $out = [];
    foreach (['mod_md_quickpay_tokens', 'mod_md_quickpay_links', 'mod_md_quickpay_payments', 'mod_md_quickpay_kv', 'mod_md_pause_reminders', 'mod_md_pause_reminder_services', 'mod_md_pause_service_state', 'mod_md_pause_reminder_logs'] as $t) {
        $out[$t] = hash('sha256', json_encode(Capsule::table($t)->orderBy(Capsule::schema()->hasColumn($t, 'id') ? 'id' : (Capsule::schema()->hasColumn($t, 'k') ? 'k' : 'service_id'))->get()->all()));
    }
    return $out;
};
Fx::purge();
Fixtures::purgeTestClients();
Sc::fresh(['enabled' => false]);
Fx::resetModuleData();

group('Synthetic standalone data survives handover, upgrade and reactivation untouched');
$svc = Fx::service(Sc::$clientId);
$inv = Sc::invoice('500.00');
Capsule::table('tblinvoiceitems')->where('invoiceid', $inv)->update(['type' => 'Hosting', 'relid' => $svc]);
$inv2 = Sc::invoice('300.00');
Fx::setHostingProtection(true);
Kv::set('state:pause_reminders', 'enabled');
Kv::set('state:quick_pay', 'enabled');
Features::reset();
Features::load('pause_reminders');
Features::load('quick_pay');
// -- records as the standalone addons would have left them (written through the same code paths) --
$r = MdBillingSuite\PauseReminders\Container::reminders()->savePause($inv, 1, ['pause' => 1, 'hosting' => 1, 'hosting_form' => 1, 'services' => [$svc], 'reason' => 'synthetic']);
ok($r['ok'], json_encode($r));
$token = TokenService::tokenFor($inv2, Sc::$clientId);
[$link] = Sc::liveLink($inv2);
$pid = Sc::$rzp->pay($link->rzp_link_id);
Sc::event('payment_link.paid', $link->rzp_link_id, $pid);
$tokenForOpen = TokenService::tokenFor($inv, Sc::$clientId);
$fp = fn() => hash('sha256', (string) Secrets::get('token_secret') . '|' . (string) Secrets::get('webhook_secret'));
$before = $snapshot();
$fpBefore = $fp();
$paidBefore = Sc::ledger($pid)->state;

t('upgrade() twice is idempotent: every module row byte-identical', function () use ($snapshot, $before) {
    Lifecycle::upgrade([]);
    Lifecycle::upgrade([]);
    eq($before, $snapshot());
});
t('activate() on an already populated installation keeps rows, secrets and feature states', function () use ($snapshot, $before, $fp, $fpBefore) {
    $res = Lifecycle::activate();
    eq('success', $res['status'], json_encode($res));
    eq($before, $snapshot());
    Secrets::flush();
    eq($fpBefore, $fp());
    eq('enabled', Features::state('pause_reminders'), 'activation never silently changes an existing state');
});
t('a payment URL issued before the handover still resolves (same secret, same invoice, same owner)', function () use ($tokenForOpen, $inv) {
    $ref = TokenService::resolve($tokenForOpen);
    ok($ref !== null && $ref['invoice_id'] === $inv);
});
t('protection claim and saved original survived: release restores the exact original', function () use ($svc, $inv) {
    eq(1, (int) Fx::svc($svc)['overideautosuspend']);
    $res = MdBillingSuite\PauseReminders\Container::hosting()->release($inv, $svc, 1, 'migration test');
    ok($res['ok'], json_encode($res));
    eq([0, '0000-00-00'], [(int) Fx::svc($svc)['overideautosuspend'], Fx::svc($svc)['overidesuspenduntil']]);
});
t('the booked payment and its ledger row are unchanged', function () use ($pid, $paidBefore) {
    eq($paidBefore, Sc::ledger($pid)->state);
    eq(1, Sc::txCount($pid));
});

group('Interrupted setup is recoverable');
t('missing shared-state table and a missing rate-limit table are recreated by activate(); other data untouched', function () use ($snapshot) {
    $before = $snapshot();
    Capsule::statement('RENAME TABLE mod_md_bsuite_kv TO mod_md_bsuite_kv_off');
    Capsule::statement('DROP TABLE mod_md_quickpay_hits');                    // volatile counters only
    Kv::flush();
    try {
        $res = Lifecycle::activate();
        eq('success', $res['status'], json_encode($res));
        ok(Capsule::schema()->hasTable('mod_md_quickpay_hits'));
        ok(Capsule::schema()->hasTable('mod_md_bsuite_kv'));
        eq($before, $snapshot());
    } finally {
        Capsule::statement('DROP TABLE IF EXISTS mod_md_bsuite_kv');
        Capsule::statement('RENAME TABLE mod_md_bsuite_kv_off TO mod_md_bsuite_kv');
        Kv::flush();
    }
});
t('activation fails SAFELY (no fatal, clear error) if a shared table is unusable', function () {
    Capsule::statement('RENAME TABLE mod_md_quickpay_kv TO mod_md_quickpay_kv_off');
    try {
        Capsule::statement("CREATE TABLE mod_md_quickpay_kv (k VARCHAR(8) NOT NULL PRIMARY KEY) ENGINE=InnoDB");   // wrong shape: not ours
        $res = Lifecycle::activate();
        ok($res['status'] === 'error' || $res['status'] === 'success');           // must return, never throw
        ok(is_string($res['description']));
    } finally {
        Capsule::statement('DROP TABLE IF EXISTS mod_md_quickpay_kv');
        Capsule::statement('RENAME TABLE mod_md_quickpay_kv_off TO mod_md_quickpay_kv');
        Secrets::flush();
    }
});

group('Retirement stubs and rollback (copies of the standalone files in a temp WHMCS tree)');
$legacyDir = $tmp . '/whmcs/modules/addons/md_quickpay';
$bk = $tmp . '/backup';
mkdir($bk, 0777, true);
$ps = fn(string $script, array $args) => shell_exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($repo . '/tools/' . $script) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
$cpdir = function (string $from, string $to) use (&$cpdir) {
    @mkdir($to, 0777, true);
    foreach (scandir($from) as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        is_dir("$from/$f") ? $cpdir("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
    }
};
$cpdir($legacySrc, $legacyDir);
$cpdir($legacySrc, $bk . '/files_md_quickpay');
$origHooks = file_get_contents($legacyDir . '/hooks.php');
t('an un-retired, registered legacy copy is detected as a conflict (hooks, cron, admin, endpoints are all blocked for the feature)', function () use ($tmp) {
    $dir = $tmp . '/whmcs/modules/addons';
    Capsule::table('tbladdonmodules')->insert(['module' => 'md_quickpay', 'setting' => 'version', 'value' => '0.1.0']);
    $c = new ReflectionClass(Legacy::class);
    try {
        // Legacy reads MDBS_LEGACY_DIR once defined by the harness (sys temp); copy our simulated tree there
        $sim = MDBS_LEGACY_DIR . '/md_quickpay';
        @mkdir($sim, 0777, true);
        copy($dir . '/md_quickpay/hooks.php', $sim . '/hooks.php');
        Legacy::flush();
        ok(Legacy::conflict('quick_pay') !== null);
        ok(!Features::active('quick_pay') && !Features::newOperationsAllowed('quick_pay'));
    } finally {
        Capsule::table('tbladdonmodules')->where('module', 'md_quickpay')->delete();
        @unlink(MDBS_LEGACY_DIR . '/md_quickpay/hooks.php');
        Legacy::flush();
    }
});
t('retire-legacy.ps1 replaces every entry point with stubs and keeps the originals in the backup', function () use ($ps, $tmp, $legacyDir, $bk, $origHooks) {
    $out = $ps('retire-legacy.ps1', ['-Module', 'md_quickpay', '-Whmcs', $tmp . '/whmcs', '-BackupDir', $bk]);
    ok(strpos((string) $out, 'Retired md_quickpay') !== false, (string) $out);
    foreach (['hooks.php', 'md_quickpay.php', 'pay.php', 'webhook.php'] as $f) {
        ok(strpos(file_get_contents("$legacyDir/$f"), 'MDBS_RETIRED') !== false, "$f is a stub");
    }
    ok(strpos(file_get_contents("$legacyDir/hooks.php"), 'add_hook(') === false, 'the stub registers no hooks');
    ok(strpos(file_get_contents("$legacyDir/pay.php"), '410') !== false && strpos(file_get_contents("$legacyDir/webhook.php"), '410') !== false, 'legacy endpoints answer 410 Gone');
    eq($origHooks, file_get_contents($bk . '/files_md_quickpay/hooks.php'), 'original preserved');
    ok(strpos(file_get_contents("$legacyDir/md_quickpay.php"), "'status' => 'error'") !== false, 'legacy activate() refuses');
});
t('a retired (stub) copy that is still registered in WHMCS is NOT a conflict; detection ignores it', function () use ($tmp, $legacyDir) {
    Capsule::table('tbladdonmodules')->insert(['module' => 'md_quickpay', 'setting' => 'version', 'value' => '0.1-retired']);
    @mkdir(MDBS_LEGACY_DIR . '/md_quickpay', 0777, true);
    copy($legacyDir . '/hooks.php', MDBS_LEGACY_DIR . '/md_quickpay/hooks.php');
    copy($legacyDir . '/md_quickpay.php', MDBS_LEGACY_DIR . '/md_quickpay/md_quickpay.php');
    try {
        Legacy::flush();
        eq(null, Legacy::conflict('quick_pay'));
    } finally {
        Capsule::table('tbladdonmodules')->where('module', 'md_quickpay')->delete();
        @unlink(MDBS_LEGACY_DIR . '/md_quickpay/hooks.php');
        @unlink(MDBS_LEGACY_DIR . '/md_quickpay/md_quickpay.php');
        Legacy::flush();
    }
});
t('a stale WHMCS hook cache that still lists the retired addon causes NO duplicate processing (one EmailPreSend result source)', function () use ($tmp, $legacyDir, $inv2) {
    // child process boots WHMCS with AddonModulesHooks = "md_quickpay,mdbillingsuite_whmcs" while the retired stub is in place
    $liveLegacy = 'D:/Laragon/www/whmcs8/modules/addons/md_quickpay';
    ok(strpos(file_get_contents($liveLegacy . '/hooks.php'), 'MDBS_RETIRED') !== false, 'the local legacy copy is retired');
    $old = \WHMCS\Config\Setting::getValue('AddonModulesHooks');
    $script = $tmp . '/child.php';
    file_put_contents($script, '<?php chdir("D:/Laragon/www/whmcs8"); ob_start(); require "D:/Laragon/www/whmcs8/init.php"; ob_end_clean();'
        . '$n = 0; foreach ((array) run_hook("EmailPreSend", ["messagename" => "Invoice Created", "relid" => ' . (int) $inv2 . ', "mergefields" => []]) as $r) { if (is_array($r) && array_key_exists("md_payment_url", $r)) { $n++; } }'
        . 'echo "responders=$n hooksSetting=" . \WHMCS\Config\Setting::getValue("AddonModulesHooks");');
    try {
        \WHMCS\Config\Setting::setValue('AddonModulesHooks', 'md_quickpay,mdbillingsuite_whmcs');
        $out = shell_exec(escapeshellarg(getenv('MDQP_PHP') ?: PHP_BINARY) . ' -c ' . escapeshellarg((string) getenv('MDQP_INI')) . ' ' . escapeshellarg($script) . ' 2>&1');
    } finally {
        \WHMCS\Config\Setting::setValue('AddonModulesHooks', $old);
    }
    ok(strpos((string) $out, 'responders=1') !== false, (string) $out);
});
t('the PRE-RELEASE identifier md_billing_suite is a legacy owner too: active + un-retired blocks BOTH features, its retirement stub does not', function () use ($repo) {
    $sim = MDBS_LEGACY_DIR . '/md_billing_suite';
    @mkdir($sim, 0777, true);
    Capsule::table('tbladdonmodules')->insert(['module' => 'md_billing_suite', 'setting' => 'version', 'value' => '0.1.0']);
    try {
        file_put_contents($sim . '/hooks.php', "<?php add_hook('EmailPreSend', 1, fn() => []);\n");
        Legacy::flush();
        ok(Legacy::conflict('quick_pay') !== null && Legacy::conflict('pause_reminders') !== null, 'both features blocked');
        ok(strpos((string) Legacy::conflict('quick_pay'), 'md_billing_suite') !== false);
        copy($repo . '/tools/legacy-retire/md_billing_suite/hooks.php', $sim . '/hooks.php');
        copy($repo . '/tools/legacy-retire/md_billing_suite/md_billing_suite.php', $sim . '/md_billing_suite.php');
        Legacy::flush();
        eq(null, Legacy::conflict('quick_pay'));
        eq(null, Legacy::conflict('pause_reminders'));
    } finally {
        Capsule::table('tbladdonmodules')->where('module', 'md_billing_suite')->delete();
        @unlink($sim . '/hooks.php');
        @unlink($sim . '/md_billing_suite.php');
        Legacy::flush();
    }
});t('restore-legacy.ps1 brings the original files back byte-for-byte (rollback)', function () use ($ps, $tmp, $legacyDir, $bk, $origHooks) {
    $out = $ps('restore-legacy.ps1', ['-Module', 'md_quickpay', '-Whmcs', $tmp . '/whmcs', '-BackupDir', $bk]);
    ok(strpos((string) $out, 'Restored md_quickpay') !== false, (string) $out);
    eq($origHooks, file_get_contents($legacyDir . '/hooks.php'));
    eq(hash_file('sha256', $legacySrc2 = 'D:/Laragon/www/md_quickpay/modules/addons/md_quickpay/md_quickpay.php'), hash_file('sha256', $legacyDir . '/md_quickpay.php'));
});
t('retiring a module that does not exist locally is a harmless no-op; a retire without a backup is refused', function () use ($ps, $tmp) {
    $o1 = $ps('retire-legacy.ps1', ['-Module', 'pause_reminders', '-Whmcs', $tmp . '/whmcs', '-BackupDir', $tmp . '/backup']);
    ok(strpos((string) $o1, 'Nothing to retire') !== false, (string) $o1);
    mkdir($tmp . '/whmcs/modules/addons/pause_reminders', 0777, true);
    file_put_contents($tmp . '/whmcs/modules/addons/pause_reminders/hooks.php', "<?php // original\n");
    $o2 = $ps('retire-legacy.ps1', ['-Module', 'pause_reminders', '-Whmcs', $tmp . '/whmcs', '-BackupDir', $tmp . '/backup']);
    ok(strpos((string) $o2, 'refusing') !== false, (string) $o2);
    eq("<?php // original\n", file_get_contents($tmp . '/whmcs/modules/addons/pause_reminders/hooks.php'), 'untouched without a backup');
});

// cleanup
$rm = function (string $p) use (&$rm) {
    foreach (is_dir($p) ? array_diff(scandir($p), ['.', '..']) : [] as $f) {
        is_dir("$p/$f") ? $rm("$p/$f") : @unlink("$p/$f");
    }
    @rmdir($p);
};
$rm($tmp);
Fx::purge();
Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Fx::resetModuleData();
Fixtures::resetModuleData();
Kv::set('state:pause_reminders', 'disabled');
Kv::set('state:quick_pay', 'disabled');
Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', 'enable_hosting_protection')->update(['value' => '']);
finish();