<?php
/** WHMCS RUNTIME (combined): feature independence, shared hooks, failure isolation, legacy-ownership guard. */
require __DIR__ . '/boot.php';

use MdBillingSuite\Core\Features;
use MdBillingSuite\Core\Kv;
use MdBillingSuite\Core\Legacy;
use MdBillingSuite\Core\Hooks;
use MdBillingSuite\PauseReminders\Container;
use MdBillingSuite\QuickPay\Services;
use WHMCS\Database\Capsule;

if (\WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    fwrite(STDERR, "Suite not activated before boot\n");
    exit(2);
}
const ADMIN = 1;

Fx::purge();
Fixtures::purgeTestClients();
Fx::setHostingProtection(true);
$setup = function (string $pr = 'enabled', string $qp = 'enabled') {
    Sc::fresh(['enabled' => false]);              // QP fixtures + mocks (also resets QP tables)
    Fx::resetModuleData();                         // PR tables, PR state = enabled
    Kv::set('state:pause_reminders', $pr);
    Kv::set('state:quick_pay', $qp);
    Features::reset();
    Legacy::flush();
    \MdBillingSuite\PauseReminders\Support::setNewOperationsAllowed($pr === 'enabled');
    Features::load('pause_reminders');
    Features::load('quick_pay');
    \MdBillingSuite\PauseReminders\Support::setNewOperationsAllowed($pr === 'enabled');
};
$email = function (string $tpl, int $relid): array {
    $out = [];
    foreach ((array) run_hook('EmailPreSend', ['messagename' => $tpl, 'relid' => $relid, 'mergefields' => []]) as $r) {
        if (is_array($r)) {
            $out = array_merge($out, $r);
        }
    }
    return $out;
};
$pause = fn(int $inv, bool $hosting = false, array $svc = []) => Container::reminders()->savePause($inv, ADMIN, array_filter([
    'pause' => 1, 'hosting' => $hosting ? 1 : 0, 'hosting_form' => $hosting ? 1 : 0, 'services' => $svc, 'reason' => 'test']));
$REM = 'Invoice Payment Reminder';

group('Hooks registered once and dispatched by WHMCS to the right feature');
$setup();
t('EmailPreSend: paused invoice -> reminder aborted; other invoice and other templates untouched; URL supplied by Quick Pay', function () use ($email, $pause, $REM) {
    $a = Sc::invoice('500.00');
    $b = Sc::invoice('300.00');
    $r = $pause($a);
    ok($r['ok'], json_encode($r));
    ok(!empty($email($REM, $a)['abortsend']), 'reminder of the paused invoice is aborted');
    $created = $email('Invoice Created', $a);
    ok(empty($created['abortsend']), 'invoice-created email of the same invoice is NOT aborted');
    ok(!empty($created['md_payment_url']), 'and still carries the payment URL');
    $other = $email($REM, $b);
    ok(empty($other['abortsend']), 'reminder of an unrelated invoice is sent');
    ok(!empty($other['md_payment_url']));
    ok(empty($email('Invoice Payment Confirmation', $a)['abortsend']), 'payment confirmation never suppressed');
    ok(empty($email('Client Signup Email', $a)['abortsend']), 'numeric id collision with a non-invoice template cannot suppress it');
    eq(0, Sc::apiCalls(), 'building the merge field never calls Razorpay');
});
t('an aborted reminder skips Quick Pay work entirely (no URL computed for an email that is not sent)', function () use ($email, $REM) {
    $inv = Capsule::table('mod_md_pause_reminders')->value('invoice_id');
    $r = $email($REM, (int) $inv);
    ok(!empty($r['abortsend']) && !isset($r['md_payment_url']));
});
t('each WHMCS hook is registered exactly once by the suite (no duplicate processing)', function () {
    $src = file_get_contents(MDBS_WHMCS_ROOT . '/modules/addons/mdbillingsuite_whmcs/hooks.php');
    preg_match_all("/add_hook\('([A-Za-z]+)'/", $src, $m);
    eq(count($m[1]), count(array_unique($m[1])), 'duplicate registration in hooks.php');
    foreach (['EmailPreSend', 'EmailTplMergeFields', 'InvoicePaid', 'InvoiceCancelled', 'InvoiceChangeGateway', 'UpdateInvoiceTotal', 'DailyCronJob', 'AfterCronJob', 'AdminInvoicesControlsOutput'] as $h) {
        ok(in_array($h, $m[1], true), $h);
    }
});

group('Independent feature states');
t('Pause Reminders disabled: existing pauses keep suppressing, but NO new pause can start; Quick Pay unaffected', function () use ($setup, $email, $pause, $REM) {
    $setup('enabled', 'enabled');
    $a = Sc::invoice('500.00');
    ok($pause($a)['ok']);
    $setup('disabled', 'enabled');                // keeps tables? setup() resets PR data -> re-create the pause first
    Fx::resetModuleData();
    $setup('enabled', 'enabled');
    $a = Sc::invoice('500.00');
    ok($pause($a)['ok']);
    Kv::set('state:pause_reminders', 'disabled');
    Features::reset();
    Features::load('pause_reminders');
    ok(!empty($email($REM, $a)['abortsend']), 'existing pause still honoured while "disabled" (nothing is silently abandoned)');
    $b = Sc::invoice('250.00');
    $r = $pause($b);
    ok(!$r['ok'] && $r['code'] === 'feature_disabled', json_encode($r));
    ok(!empty($email('Invoice Created', $b)['md_payment_url']), 'Quick Pay works without Pause Reminders');
});
t('Pause Reminders inactive: no suppression and no PR hook work at all', function () use ($setup, $email, $pause, $REM) {
    $setup('enabled', 'enabled');
    $a = Sc::invoice('500.00');
    ok($pause($a)['ok']);
    Kv::set('state:pause_reminders', 'inactive');
    Features::reset();
    ok(empty($email($REM, $a)['abortsend']));
    ok(!empty($email($REM, $a)['md_payment_url']));
});
t('Quick Pay disabled: no payment URL, reminder suppression unaffected, reconciliation of an existing link still works', function () use ($setup, $email, $pause, $REM) {
    $setup('enabled', 'enabled');
    $a = Sc::invoice('500.00');
    [$link] = Sc::liveLink($a);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    $b = Sc::invoice('120.00');
    ok($pause($b)['ok']);
    Kv::set('state:quick_pay', 'disabled');
    Features::reset();
    Legacy::flush();
    ok(empty($email('Invoice Created', $b)['md_payment_url']), 'no URL while new links are disabled');
    ok(!empty($email($REM, $b)['abortsend']));
    eq('ok', Sc::event('payment_link.paid', $link->rzp_link_id, $pid), 'webhook still reconciles while disabled/draining');
    eq('Paid', Sc::inv($a)['status']);
});
t('neither feature enabled (clean-install defaults): nothing happens', function () use ($setup, $email, $REM) {
    $setup('disabled', 'disabled');
    $a = Sc::invoice('500.00');
    $r = $email($REM, $a);
    ok(empty($r['abortsend']) && empty($r['md_payment_url']));
    eq(0, Sc::apiCalls());
});
t('Razorpay absent / unavailable: invoice emails are unaffected and never error', function () use ($setup, $email, $pause, $REM) {
    $setup();
    Sc::$cfg->active = false;
    $a = Sc::invoice('500.00');
    $r = $email('Invoice Created', $a);
    ok(empty($r['md_payment_url']) && empty($r['abortsend']));
    ok($pause($a)['ok']);
    ok(!empty($email($REM, $a)['abortsend']), 'Pause Reminders works without Razorpay');
});
t('Razorpay API unreachable: emails still never touch the API', function () use ($setup, $email) {
    $setup();
    Sc::$rzp->unreachable = 99;
    $a = Sc::invoice('500.00');
    $email('Invoice Created', $a);
    eq(0, Sc::apiCalls());
});

group('Failure isolation between features');
t('an exception inside Pause Reminders does not stop Quick Pay (and the email is still sent)', function () use ($setup, $email, $pause, $REM) {
    $setup();
    $a = Sc::invoice('500.00');
    ok($pause($a)['ok']);
    Capsule::statement('RENAME TABLE mod_md_pause_reminders TO mod_md_pause_reminders_off');
    try {
        $r = $email('Invoice Created', $a);
        ok(!empty($r['md_payment_url']), 'Quick Pay still supplies its URL');
        $r = $email($REM, $a);
        ok(empty($r['abortsend']), 'fail open: the reminder is sent normally when the guard cannot decide');
    } finally {
        Capsule::statement('RENAME TABLE mod_md_pause_reminders_off TO mod_md_pause_reminders');
    }
});
t('an exception inside Quick Pay does not stop Pause Reminders', function () use ($setup, $email, $pause, $REM) {
    $setup();
    $a = Sc::invoice('500.00');
    ok($pause($a)['ok']);
    Capsule::statement('RENAME TABLE mod_md_quickpay_tokens TO mod_md_quickpay_tokens_off');
    try {
        $r = $email($REM, $a);
        ok(!empty($r['abortsend']), 'reminder still suppressed');
        $r = $email('Invoice Created', $a);
        ok(empty($r['md_payment_url']), 'merge field empty, no exception');
    } finally {
        Capsule::statement('RENAME TABLE mod_md_quickpay_tokens_off TO mod_md_quickpay_tokens');
    }
});
t('Features::run contains Throwables (including a feature that cannot be loaded)', function () {
    eq('d', Features::run('quick_pay', function () { throw new \RuntimeException('boom'); }, 'd'));
    eq('d', Features::run('quick_pay', function () { throw new \Error('fatal-ish'); }, 'd'));
    eq('d', Features::run('nonexistent', fn() => 'x', 'd'));
});

group('Invoice lifecycle with both features (real WHMCS hooks)');
t('customer pays through Quick Pay while reminders are paused and hosting is protected: pause completed, protection released, ledger applied', function () use ($setup, $pause) {
    $setup();
    $svc = Fx::service(Sc::$clientId);
    $inv = Sc::invoice('500.00');
    Capsule::table('tblinvoiceitems')->where('invoiceid', $inv)->update(['type' => 'Hosting', 'relid' => $svc]);
    $r = $pause($inv, true, [$svc]);
    ok($r['ok'], json_encode($r));
    eq(1, (int) Fx::svc($svc)['overideautosuspend']);
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    eq('ok', Sc::event('payment_link.paid', $link->rzp_link_id, $pid));
    eq('Paid', Sc::inv($inv)['status']);
    eq('applied', Sc::ledger($pid)->state);
    eq('completed', Capsule::table('mod_md_pause_reminders')->where('invoice_id', $inv)->value('status'));
    eq(0, (int) Fx::svc($svc)['overideautosuspend'], 'native override restored');
    eq('paid', Sc::link($inv)->status);
});
t('one of two protected invoices paid through Quick Pay: the other still protects the service', function () use ($setup, $pause) {
    $setup();
    $svc = Fx::service(Sc::$clientId);
    $a = Sc::invoice('500.00');
    $b = Sc::invoice('400.00');
    foreach ([$a, $b] as $i) {
        Capsule::table('tblinvoiceitems')->where('invoiceid', $i)->update(['type' => 'Hosting', 'relid' => $svc]);
        ok($pause($i, true, [$svc])['ok']);
    }
    [$link] = Sc::liveLink($a);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    Sc::event('payment_link.paid', $link->rzp_link_id, $pid);
    eq(1, (int) Fx::svc($svc)['overideautosuspend'], 'still protected by invoice B');
    eq(1, Container::store()->countProtections($svc, ['active', 'pending']));
});
t('invoice cancelled while a link is live and hosting is protected: link queued for cancellation, protection released', function () use ($setup, $pause) {
    $setup();
    $svc = Fx::service(Sc::$clientId);
    $inv = Sc::invoice('500.00');
    Capsule::table('tblinvoiceitems')->where('invoiceid', $inv)->update(['type' => 'Hosting', 'relid' => $svc]);
    ok($pause($inv, true, [$svc])['ok']);
    Sc::liveLink($inv);
    eq('success', localAPI('UpdateInvoice', ['invoiceid' => $inv, 'status' => 'Cancelled'])['result']);
    ok(in_array(Sc::link($inv)->status, ['cancel_pending', 'cancelled'], true), Sc::link($inv)->status);
    eq(0, (int) Fx::svc($svc)['overideautosuspend']);
});
t('amount changed / gateway changed do not disturb a pause; the link follows the invoice', function () use ($setup, $pause) {
    $setup();
    $inv = Sc::invoice('500.00');
    ok($pause($inv)['ok']);
    Sc::liveLink($inv);
    localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => 'mdbs-part-' . bin2hex(random_bytes(3)), 'gateway' => 'banktransfer', 'amount' => '100.00']);
    ok(in_array(Sc::link($inv)->status, ['cancel_pending', 'cancelled'], true), 'link no longer matches the balance');
    eq('paused', Capsule::table('mod_md_pause_reminders')->where('invoice_id', $inv)->value('status'), 'partial payment never ends the pause');
});

group('Legacy ownership guard (single owner of the shared tables)');
$legacyRow = fn(bool $on) => $on
    ? Capsule::table('tbladdonmodules')->insert(['module' => 'md_quickpay', 'setting' => 'version', 'value' => '0.1.0'])
    : Capsule::table('tbladdonmodules')->where('module', 'md_quickpay')->delete();
t('a legacy addon that is registered but only has retired stubs is no conflict', function () use ($legacyRow) {
    $dir = MDBS_LEGACY_DIR . '/md_quickpay';
    @mkdir($dir, 0777, true);
    file_put_contents($dir . '/hooks.php', "<?php // MDBS_RETIRED\n");
    $legacyRow(true);
    Legacy::flush();
    eq(null, Legacy::conflict('quick_pay'));
    $legacyRow(false);
});
t('an ACTIVE un-retired legacy addon blocks the feature: hooks, enabling, endpoints, activation', function () use ($setup, $email, $legacyRow) {
    $setup();
    $dir = MDBS_LEGACY_DIR . '/md_quickpay';
    @mkdir($dir, 0777, true);
    file_put_contents($dir . '/hooks.php', "<?php add_hook('EmailPreSend', 1, fn() => []);\n");
    $legacyRow(true);
    Legacy::flush();
    try {
        ok(Legacy::conflict('quick_pay') !== null);
        eq(null, Legacy::conflict('pause_reminders'));
        $a = Sc::invoice('500.00');
        ok(empty($email('Invoice Created', $a)['md_payment_url']), 'blocked feature does no work in hooks');
        ok(!Features::newOperationsAllowed('quick_pay'));
        ok(!Features::active('quick_pay'));
        [$ok] = Features::setState('quick_pay', 'enabled');
        ok(!$ok, 'cannot be enabled while the legacy addon owns it');
        $act = MdBillingSuite\Core\Lifecycle::activate();
        eq('error', $act['status']);
        ok(strpos($act['description'], 'md_quickpay') !== false);
        ok(!\MdBillingSuite\QuickPay\Settings::enabled());
        $cron = MdBillingSuite\Core\Features::run('quick_pay', fn() => 'ran', 'skipped');
        eq('skipped', $cron);
    } finally {
        $legacyRow(false);
        @unlink($dir . '/hooks.php');
        Legacy::flush();
    }
    ok(Legacy::conflict('quick_pay') === null);
});
t('a legacy copy that is present but NOT registered in WHMCS is harmless', function () use ($legacyRow) {
    $dir = MDBS_LEGACY_DIR . '/md_quickpay';
    @mkdir($dir, 0777, true);
    file_put_contents($dir . '/hooks.php', "<?php add_hook('EmailPreSend', 1, fn() => []);\n");
    $legacyRow(false);
    Legacy::flush();
    eq(null, Legacy::conflict('quick_pay'));
    @unlink($dir . '/hooks.php');
});

group('Operational warnings (Overview)');
t('a stale cron heartbeat with open obligations is reported; a fresh one is not', function () use ($setup) {
    $setup();
    $inv = Sc::invoice('500.00');
    Sc::liveLink($inv);
    Kv::set('heartbeat', date('Y-m-d H:i:s', time() - 40 * 3600));
    // (render() itself needs a logged-in role; the overview builder is exercised directly)
    $m = new ReflectionMethod(MdBillingSuite\Core\AdminRouter::class, 'overview');
    $m->setAccessible(true);
    $stale = (string) $m->invoke(null, 'addonmodules.php?module=mdbillingsuite_whmcs');
    ok(strpos($stale, 'daily cron has not run') !== false, 'stale heartbeat warning');
    Kv::set('heartbeat', date('Y-m-d H:i:s'));
    $fresh = (string) $m->invoke(null, 'addonmodules.php?module=mdbillingsuite_whmcs');
    ok(strpos($fresh, 'daily cron has not run') === false);
    ok(strpos($fresh, '>1<') !== false || strpos($fresh, '1</td>') !== false, 'live link counted');
});
group('State transitions and obligations');
t('"inactive" is refused while obligations exist and accepted when they are resolved', function () use ($setup) {
    $setup();
    $a = Sc::invoice('500.00');
    Sc::liveLink($a);
    [$ok, $msg] = Features::setState('quick_pay', 'inactive');
    ok(!$ok, $msg);
    Capsule::table('mod_md_quickpay_links')->delete();
    [$ok, $msg] = Features::setState('quick_pay', 'inactive');
    ok($ok, $msg);
    Features::setState('quick_pay', 'enabled');
});
t('suite deactivation is refused with a live link and leaves the addon active; PR protection is NOT touched when Quick Pay blocks', function () use ($setup, $pause) {
    $setup();
    $svc = Fx::service(Sc::$clientId);
    $inv = Sc::invoice('500.00');
    Capsule::table('tblinvoiceitems')->where('invoiceid', $inv)->update(['type' => 'Hosting', 'relid' => $svc]);
    ok($pause($inv, true, [$svc])['ok']);
    Sc::liveLink($inv);
    $res = MdBillingSuite\Core\Lifecycle::deactivate();
    eq('error', $res['status']);
    eq(1, (int) Fx::svc($svc)['overideautosuspend'], 'nothing was restored by a refused deactivation');
});

Fx::purge();
Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Fx::resetModuleData();
Sc::fresh(['enabled' => false]);
Kv::set('state:pause_reminders', 'disabled');
Kv::set('state:quick_pay', 'disabled');
finish();