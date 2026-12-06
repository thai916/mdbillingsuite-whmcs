<?php
/** WHMCS RUNTIME: addon lifecycle, schema, secrets, deactivation guard. Real WHMCS + MySQL. */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\Schema;
use MdBillingSuite\QuickPay\Secrets;
use MdBillingSuite\QuickPay\Settings;
use MdBillingSuite\QuickPay\TokenService;
use MdBillingSuite\QuickPay\Urls;
use WHMCS\Database\Capsule;

$addon = new \WHMCS\Module\Addon();
$addon->load('mdbillingsuite_whmcs');
$rows = fn() => Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->count();

// WHMCS's admin controller (needs a login, not driven here) is emulated by Fixtures::activateAddon() /
// deactivateAddon(): module function + WHMCS persistence + the cached addon/hook lists. Addon::deactivate()
// itself is NotImplemented in WHMCS. This is stated in the test report.
$doActivate = fn() => Fixtures::activateAddon();
$doDeactivate = fn() => Fixtures::deactivateAddon();

group('Activation');
// start from a known state: deactivated (guard permitting)
Fixtures::resetModuleData();
Capsule::table('mod_md_quickpay_payments')->delete();
if ($rows() > 0) {
    $doDeactivate();
}
t('module is not active before the test', fn() => eq(0, $rows()));

t('activate() succeeds and WHMCS persists the activation', function () use ($doActivate, $rows, $addon) {
    $res = $doActivate();
    eq('success', $res['status'], json_encode($res));
    ok($rows() >= 1, 'WHMCS stored addon rows');
    ok($addon->isModuleEnabled('mdbillingsuite_whmcs'));
});
t('all five tables exist and are InnoDB utf8mb4', function () {
    $names = [];
    foreach (Capsule::select("SHOW TABLE STATUS LIKE 'mod_md_quickpay_%'") as $s) {
        $names[$s->Name] = [$s->Engine, $s->Collation];
    }
    eq(['mod_md_quickpay_hits', 'mod_md_quickpay_kv', 'mod_md_quickpay_links', 'mod_md_quickpay_payments', 'mod_md_quickpay_tokens'], array_keys($names));
    foreach ($names as $n => [$engine, $coll]) {
        eq('InnoDB', $engine, $n);
        eq('utf8mb4_unicode_ci', $coll, $n);
    }
});
t('uniqueness constraints exist (one live link per invoice, one ledger row per payment, one token per invoice)', function () {
    $idx = fn($table) => Capsule::select("SHOW INDEX FROM $table");
    $u = function ($table) use ($idx) {
        $out = [];
        foreach ($idx($table) as $i) {
            if ((int) $i->Non_unique === 0) {
                $out[$i->Key_name][] = $i->Column_name;
            }
        }
        return $out;
    };
    eq(['invoice_id', 'active'], $u('mod_md_quickpay_links')['uq_one_live_link']);
    ok(isset($u('mod_md_quickpay_links')['mod_md_quickpay_links_reference_id_unique']), 'reference_id unique');
    ok(isset($u('mod_md_quickpay_links')['mod_md_quickpay_links_rzp_link_id_unique']), 'rzp_link_id unique');
    ok(isset($u('mod_md_quickpay_payments')['mod_md_quickpay_payments_rzp_payment_id_unique']), 'payment id unique');
    ok(isset($u('mod_md_quickpay_tokens')['mod_md_quickpay_tokens_invoice_id_unique']), 'token per invoice');
    ok(isset($u('mod_md_quickpay_tokens')['mod_md_quickpay_tokens_token_hash_unique']), 'token hash unique');
});
t('database really refuses a second live link for one invoice, but allows terminal history', function () {
    $mk = fn($status, $active, $ref) => Capsule::table('mod_md_quickpay_links')->insert([
        'invoice_id' => 99901, 'client_id' => 1, 'amount_paise' => 100, 'currency' => 'INR', 'env' => 'live',
        'status' => $status, 'active' => $active, 'reference_id' => $ref]);
    $mk('created', 1, 'ref_a');
    throws(\Throwable::class, fn() => $mk('created', 1, 'ref_b'), 'second live link must be refused');
    $mk('cancelled', null, 'ref_c');
    $mk('expired', null, 'ref_d');
    eq(3, Capsule::table('mod_md_quickpay_links')->where('invoice_id', 99901)->count());
    Capsule::table('mod_md_quickpay_links')->where('invoice_id', 99901)->delete();
});
t('secrets exist, are distinct, 256-bit, and encrypted at rest', function () {
    $tok = Secrets::get('token_secret');
    $wh = Secrets::get('webhook_secret');
    ok($tok !== null && $wh !== null);
    eq(64, strlen($tok));
    ok($tok !== $wh, 'token and webhook secrets must differ');
    $stored = Capsule::table('mod_md_quickpay_kv')->where('k', 'token_secret')->value('v');
    ok(strpos($stored, 'e1:') === 0 && strpos($stored, $tok) === false, 'ciphertext only');
    $stored2 = Capsule::table('mod_md_quickpay_kv')->where('k', 'webhook_secret')->value('v');
    ok(strpos($stored2, $wh) === false);
});
t('the WHMCS encryption hash is never used as the signing key (token differs from a cc_encryption_hash derivation)', function () {
    global $cc_encryption_hash;
    $secret = Secrets::get('token_secret');
    ok($secret !== $cc_encryption_hash);
    $viaHash = MdBillingSuite\QuickPay\Security::deriveToken((string) $cc_encryption_hash, 1, 1, 'x');
    ok($viaHash !== MdBillingSuite\QuickPay\Security::deriveToken($secret, 1, 1, 'x'));
});
t('settings default safely when never saved', function () {
    Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->whereNotIn('setting', ['version', 'access'])->delete();
    Settings::flush();
    // suite: the on/off switch is the feature state (kept in mod_md_bsuite_kv, deliberately surviving deactivation); with no state row it defaults to disabled
    Capsule::table('mod_md_bsuite_kv')->where('k', 'state:quick_pay')->delete();
    \MdBillingSuite\Core\Kv::flush();
    eq(false, Settings::enabled(), 'new links off by default');
    eq(true, Settings::requireHttps(), 'HTTPS required by default');
    eq(false, Settings::allowTestKeys());
    eq(false, Settings::applyTestPayments());
    eq(30, Settings::expiryDays());
});
t('expiry setting is clamped to 1..60 days', function () {
    foreach (['999' => 60, '0' => 30, '-5' => 30, '45' => 45, 'abc' => 30, '60' => 60] as $in => $out) {
        Fixtures::setSetting('expiry_days', (string) $in);
        eq($out, Settings::expiryDays(), "in=$in");
    }
});
t('config exposes exactly the minimal admin settings', function () {
    $c = mdbillingsuite_whmcs_config();
    eq(['enable_hosting_protection', 'extra_templates', 'age_days', 'expiry_days', 'allow_test_keys', 'apply_test_payments', 'ip_source', 'allow_insecure_http'], array_keys($c['fields'])); // suite: feature on/off lives in the Settings page (Kv), not in an addon field
    eq('0.1.0', $c['version']);
    eq('Yak Brains', $c['author']);
});

group('Reactivation keeps issued URLs valid (amendment A)');
Sc::fresh();
$inv = Sc::invoice('250.00');
$tokenBefore = TokenService::tokenFor($inv, Sc::$clientId);
$secretBefore = Secrets::get('token_secret');
$webhookBefore = Secrets::get('webhook_secret');
t('token resolves while active', fn() => ok(TokenService::resolve($tokenBefore) !== null));
t('upgrade() is idempotent and keeps both secrets', function () use ($secretBefore, $webhookBefore) {
    mdbillingsuite_whmcs_upgrade(['version' => '0.1.0']);
    mdbillingsuite_whmcs_upgrade(['version' => '0.1.0']);
    Secrets::flush();
    eq($secretBefore, Secrets::get('token_secret'));
    eq($webhookBefore, Secrets::get('webhook_secret'));
    eq((string) Schema::VERSION, Capsule::table('mod_md_quickpay_kv')->where('k', 'schema_version')->value('v'));
});
t('deactivation with nothing in flight succeeds and removes only WHMCS settings rows', function () use ($doDeactivate, $rows) {
    $res = $doDeactivate();
    eq('success', $res['status'], json_encode($res));
    eq(0, $rows());
    foreach (['kv', 'links', 'payments', 'tokens', 'hits'] as $t) {
        ok(Capsule::schema()->hasTable("mod_md_quickpay_$t"), "$t preserved");
    }
});
t('while deactivated: pay/webhook/hooks treat the module as inactive', function () {
    eq(false, Settings::isInstalled());
    eq(false, Settings::enabled());
    eq([], MdBillingSuite\QuickPay\HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => 1]) === ['md_payment_url' => ''] ? [] : ['unexpected']);
});
t('reactivation keeps the SAME secrets and the SAME permanent URL', function () use ($doActivate, $tokenBefore, $secretBefore, $webhookBefore, $inv) {
    $res = $doActivate();
    eq('success', $res['status']);
    Secrets::flush();
    eq($secretBefore, Secrets::get('token_secret'), 'signing secret preserved');
    eq($webhookBefore, Secrets::get('webhook_secret'), 'webhook secret preserved');
    eq($tokenBefore, TokenService::tokenFor($inv, Sc::$clientId), 'same URL token');
    ok(TokenService::resolve($tokenBefore) !== null, 'old URL still resolves');
});

group('Safe deactivation (amendment F)');
$doActivate();
$mkLink = fn($status, $recon = 'none', $active = 1) => Capsule::table('mod_md_quickpay_links')->insertGetId([
    'invoice_id' => 99902, 'client_id' => 1, 'amount_paise' => 100, 'currency' => 'INR', 'env' => 'live',
    'status' => $status, 'active' => $active, 'recon_status' => $recon, 'reference_id' => 'r_' . bin2hex(random_bytes(4))]);
$mkPay = fn($state) => Capsule::table('mod_md_quickpay_payments')->insertGetId([
    'rzp_payment_id' => 'pay_X' . bin2hex(random_bytes(5)), 'link_id' => 1, 'invoice_id' => 99902, 'amount_paise' => 100,
    'currency' => 'INR', 'env' => 'live', 'state' => $state]);
$clear = function () {
    Capsule::table('mod_md_quickpay_links')->where('invoice_id', 99902)->delete();
    Capsule::table('mod_md_quickpay_payments')->where('invoice_id', 99902)->delete();
};
foreach (['created' => 'live link', 'uncertain' => 'uncertain create', 'cancel_pending' => 'pending cancellation', 'creating' => 'create in progress', 'partially_paid' => 'partially paid link'] as $status => $label) {
    t("deactivation is refused with a $label", function () use ($status, $mkLink, $clear) {
        $mkLink($status);
        $res = mdbillingsuite_whmcs_deactivate();
        $clear();
        eq('error', $res['status']);
        ok(strpos($res['description'], 'SAFE-SHUTDOWN') !== false, 'points to the procedure');
    });
}
t('deactivation is refused while a closed create may still be an orphan', function () use ($mkLink, $clear) {
    $mkLink('failed', 'orphan_watch', null);
    $res = mdbillingsuite_whmcs_deactivate();
    $clear();
    eq('error', $res['status']);
});
t('deactivation is refused with a payment mid-processing', function () use ($mkPay, $clear) {
    $mkPay('processing');
    $res = mdbillingsuite_whmcs_deactivate();
    $clear();
    eq('error', $res['status']);
});
t('deactivation is refused with an unreviewed captured payment', function () use ($mkPay, $clear) {
    $mkPay('needs_review');
    $res = mdbillingsuite_whmcs_deactivate();
    $clear();
    eq('error', $res['status']);
});
t('terminal links and resolved/applied payments do not block deactivation', function () use ($mkLink, $mkPay, $clear) {
    foreach (['paid', 'cancelled', 'expired', 'failed'] as $s) {
        $mkLink($s, 'none', null);
    }
    foreach (['applied', 'applied_externally', 'resolved', 'test_recorded'] as $s) {
        $mkPay($s);
    }
    $res = mdbillingsuite_whmcs_deactivate();
    $clear();
    eq('success', $res['status'], json_encode($res));
});
t('a refused deactivation leaves the addon fully active (emulated admin flow honours status=error)', function () use ($mkLink, $clear, $rows, $doDeactivate) {
    $mkLink('created');
    $before = $rows();
    $res = $doDeactivate();
    eq('error', $res['status']);
    eq($before, $rows(), 'settings rows untouched');
    eq('mdbillingsuite_whmcs', \WHMCS\Config\Setting::getValue('AddonModulesHooks'), 'hooks still registered');
    $clear();
    echo "       note: WHMCS's real admin controller was not driven (needs a login); that it honours status=error is a pre-production check\n";
});

// leave the addon activated with safe defaults
$doActivate();
Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->whereNotIn('setting', ['version', 'access'])->delete();
Settings::flush();
Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
finish();
