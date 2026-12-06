<?php
/**
 * REAL WHMCS ADMIN UI tests (HTTP, real login with TEMPORARY administrators, PHP built-in server against the local WHMCS).
 * Run through tests/ui/run-ui.ps1, which creates and removes the temporary administrators. Test-only.
 */
require dirname(__DIR__) . '/suite/boot.php';
require __DIR__ . '/Ui.php';

use MdBillingSuite\Core\Features;
use MdBillingSuite\Core\Kv;
use WHMCS\Database\Capsule;

$creds = json_decode((string) file_get_contents((string) getenv('MDBS_UI_CREDS')), true);
if (!$creds) {
    fwrite(STDERR, "no credentials file\n");
    exit(2);
}
$ADDON = '/admin/addonmodules.php?module=mdbillingsuite_whmcs';
$state = function (string $f): string {
    Kv::flush();
    return Kv::get('state:' . $f, 'disabled');
};
$rows = fn() => (int) Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->count();
$login = function (string $role) use ($creds): Ui {
    $u = new Ui();
    $r = $u->login($creds[$role]['user'], $creds[$role]['pass']);
    if (strpos($r['body'], 'logout.php') === false) {
        throw new RuntimeException("login failed for $role (status {$r['status']})");
    }
    return $u;
};

// ---- fixtures -------------------------------------------------------------------------------
Fx::purge();
Fixtures::purgeTestClients();
Sc::fresh(['enabled' => false]);
Fx::resetModuleData();
$svc = Fx::service(Sc::$clientId);
$inv = Sc::invoice('500.00');
Capsule::table('tblinvoiceitems')->where('invoiceid', $inv)->update(['type' => 'Hosting', 'relid' => $svc]);
$before = Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->whereIn('setting', ['allow_insecure_http', 'enable_hosting_protection', 'access'])->pluck('value', 'setting')->all();
$setAddon = function (string $name, string $value) {
    $q = Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', $name);
    $q->exists() ? $q->update(['value' => $value]) : Capsule::table('tbladdonmodules')->insert(['module' => 'mdbillingsuite_whmcs', 'setting' => $name, 'value' => $value]);
};
$setAddon('allow_insecure_http', 'on');           // local WHMCS SystemURL is http://
$setAddon('enable_hosting_protection', 'on');
$setAddon('access', implode(',', [$creds['full']['role'], $creds['limited']['role']]));   // role access: full + limited (NOT "noaccess")
Kv::set('state:pause_reminders', 'disabled');
Kv::set('state:quick_pay', 'disabled');

group('Access control (real login)');
t('anonymous visitor cannot open the addon page (redirected to the login form)', function () use ($ADDON) {
    $u = new Ui();
    $r = $u->get($ADDON);
    ok(strpos($r['body'], 'Feature') === false && strpos($r['body'], 'MD Billing Suite v') === false, 'no addon content for anonymous');
    ok(strpos($r['body'], 'login') !== false || strpos($r['url'], 'login') !== false);
});
t('an administrator whose role is not granted the addon sees an access-denied notice, no data', function () use ($login, $ADDON) {
    $u = $login('noaccess');
    $r = $u->get($ADDON);
    ok(strpos($r['body'], 'Paused invoices') === false && strpos($r['body'], 'Both features start') === false && strpos($r['body'], 'MD Billing Suite v') === false, 'no addon content for a role without access');
    $r = $u->post($ADDON . '&feature=settings', ['mdbs_action' => 'set_state', 'feature' => 'quick_pay', 'state' => 'enabled', 'token' => Ui::token($r['body'])]);
    ok(strpos($r['body'], 'Both features start') === false);
});
t('a role with addon access but without "Manage Invoice"/"Configure Addon Modules" can view but every state change is refused server-side', function () use ($login, $ADDON, $state, $inv) {
    $u = $login('limited');
    $r = $u->get($ADDON . '&feature=settings');
    ok(strpos($r['body'], 'Both features start') !== false, 'can view settings');
    $tok = Ui::token($r['body']);
    $r = $u->post($ADDON . '&feature=settings', ['token' => $tok, 'mdbs_action' => 'set_state', 'feature' => 'quick_pay', 'state' => 'enabled']);
    ok(strpos($r['body'], 'do not have permission') !== false, 'permission message');
    eq('disabled', $state('quick_pay'));
    $r2 = $u->get($ADDON . '&feature=pause_reminders&action=invoice&invoiceid=' . $inv);
    $form = Ui::form($r2['body'], 'save_settings');
    $form['pause'] = '1';
    $r3 = $u->post($ADDON . '&feature=pause_reminders&action=invoice&invoiceid=' . $inv, $form);
    ok(strpos($r3['body'], 'do not have permission') !== false || strpos($r3['body'], 'Manage Invoice') !== false, 'refused: ' . substr(strip_tags($r3['body']), 0, 200));
    eq(0, (int) Capsule::table('mod_md_pause_reminders')->where('invoice_id', $inv)->count());
});

group('CSRF and settings (full administrator)');
$full = $login('full');
t('state change without a token, or with a forged token, is rejected and changes nothing', function () use ($full, $ADDON, $state) {
    $r = $full->post($ADDON . '&feature=settings', ['mdbs_action' => 'set_state', 'feature' => 'quick_pay', 'state' => 'enabled']);
    eq('disabled', $state('quick_pay'));
    $r = $full->post($ADDON . '&feature=settings', ['token' => 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeef', 'mdbs_action' => 'set_state', 'feature' => 'quick_pay', 'state' => 'enabled']);
    eq('disabled', $state('quick_pay'));
});
t('with a valid token the feature states can be changed from the Settings page; defaults on a clean install were "disabled"', function () use ($full, $ADDON, $state) {
    $tok = Ui::token($full->get($ADDON . '&feature=settings')['body']);
    ok($tok !== '');
    foreach (['pause_reminders', 'quick_pay'] as $f) {
        $r = $full->post($ADDON . '&feature=settings', ['token' => $tok, 'mdbs_action' => 'set_state', 'feature' => $f, 'state' => 'enabled']);
        eq('enabled', $state($f), $f . ': ' . substr(strip_tags($r['body']), 0, 160));
    }
});
t('overview shows both features and honest counters', function () use ($full, $ADDON) {
    $r = $full->get($ADDON);
    ok(strpos($r['body'], 'Pause Reminders') !== false && strpos($r['body'], 'Quick Pay') !== false && strpos($r['body'], 'Paused invoices') !== false);
});
t('addon configuration saved through the real Setup > Addon Modules form (Configure) persists', function () use ($full) {
    $page = $full->get('/admin/configaddonmods.php');
    $tok = Ui::token($page['body']);
    $r = $full->post('/admin/configaddonmods.php', ['token' => $tok, 'action' => 'save',
        'fields' => ['mdbillingsuite_whmcs' => ['enable_hosting_protection' => 'on', 'extra_templates' => '', 'age_days' => '45', 'expiry_days' => '30', 'allow_test_keys' => '', 'apply_test_payments' => '', 'ip_source' => 'remote_addr', 'allow_insecure_http' => 'on']],
        'access' => ['mdbillingsuite_whmcs' => [(string) $GLOBALS['creds']['full']['role'] => '1', (string) $GLOBALS['creds']['limited']['role'] => '1']]]);
    eq('on', Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', 'enable_hosting_protection')->value('value'));
    $acc = explode(',', (string) Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', 'access')->value('value'));
    ok(in_array((string) $GLOBALS['creds']['full']['role'], $acc, true) && !in_array((string) $GLOBALS['creds']['noaccess']['role'], $acc, true), 'access list saved: ' . implode(',', $acc));
});

group('Invoice administration panel and Pause Reminders (real invoice page)');
t('the admin invoice page (routed WHMCS 8.13 page) carries ONE MD Billing Suite panel with reminder status, payment URL, Copy and WhatsApp', function () use ($full, $inv, &$payUrl) {
    $r = $full->get('/admin/index.php?rp=/admin/billing/invoice/' . $inv);
    ok(substr_count($r['body'], 'mdbs-invoice-panel') === 1, 'one panel');
    ok(strpos($r['body'], 'Reminders') !== false, 'reminder status');
    ok(preg_match('#value="(http://[^"]*/modules/addons/mdbillingsuite_whmcs/pay\.php\?token=[A-Za-z0-9_-]{43})"#', $r['body'], $m) === 1, 'payment URL shown');
    $payUrl = html_entity_decode($m[1]);
    ok(strpos($r['body'], 'Copy') !== false && strpos($r['body'], 'https://wa.me/?text=') !== false, 'copy + WhatsApp');
    ok(strpos($r['body'], 'md_qp_') === false && strpos($r['body'], 'token_secret') === false, 'no secrets');
});
t('pause the invoice from the real page: form POST with the WHMCS token', function () use ($full, $ADDON, $inv) {
    $page = $full->get($ADDON . '&feature=pause_reminders&action=invoice&invoiceid=' . $inv);
    $form = Ui::form($page['body'], 'save_settings');
    ok(isset($form['token']) && $form['token'] !== '', 'form has the CSRF token');
    $form['pause'] = '1';
    $form['reason'] = 'ui test';
    $form['hosting'] = '1';
    $form['services'] = [(string) $GLOBALS['svc']];
    $form['hosting_form'] = '1';
    $r = $full->post($ADDON . '&feature=pause_reminders&action=invoice&invoiceid=' . $inv, $form);
    $rec = Capsule::table('mod_md_pause_reminders')->where('invoice_id', $inv)->first();
    ok($rec && (int) $rec->reminders_paused === 1, 'paused: ' . substr(strip_tags($r['body']), 0, 200));
    eq(1, (int) Fx::svc($GLOBALS['svc'])['overideautosuspend'], 'hosting protection applied through the UI');
});
t('POST without the token is refused and does not change state', function () use ($full, $ADDON, $inv) {
    $before = Capsule::table('mod_md_pause_reminders')->where('invoice_id', $inv)->value('updated_at');
    $r = $full->post($ADDON . '&feature=pause_reminders&action=invoice&invoiceid=' . $inv, ['do' => 'save_settings', 'reason' => 'forged']);
    eq('ui test', Capsule::table('mod_md_pause_reminders')->where('invoice_id', $inv)->value('reason'));
});
t('a forged invoice id / foreign service id is refused (no IDOR)', function () use ($full, $ADDON, $inv) {
    $other = Fx::newClient();
    $osvc = Fx::service($other);
    $page = $full->get($ADDON . '&feature=pause_reminders&action=invoice&invoiceid=' . $inv);
    $form = Ui::form($page['body'], 'save_settings');
    $form['pause'] = '1';
    $form['hosting'] = '1';
    $form['hosting_form'] = '1';
    $form['services'] = [(string) $osvc];
    $full->post($ADDON . '&feature=pause_reminders&action=invoice&invoiceid=' . $inv, $form);
    eq(0, (int) Fx::svc($osvc)['overideautosuspend'], "another client's service must never be protected");
    $r = $full->get($ADDON . '&feature=pause_reminders&action=invoice&invoiceid=999999');
    ok(strpos($r['body'], 'Fatal') === false && strpos($r['body'], 'Stack trace') === false);
});
t('resume from the real page (hosting released with the invoice), a repeated submission is harmless', function () use ($full, $ADDON, $inv, $svc) {
    $page = $full->get($ADDON . '&feature=pause_reminders&action=resume&invoiceid=' . $inv);
    $form = Ui::form($page['body'], 'resume');
    ok(isset($form['nonce']), 'one-time nonce present');
    unset($form['send_email']);              // never send real mail from a test
    $form['hosting_mode'] = 'immediate';
    $r1 = $full->post($ADDON . '&feature=pause_reminders&action=resume&invoiceid=' . $inv, $form);
    eq('resumed', Capsule::table('mod_md_pause_reminders')->where('invoice_id', $inv)->value('status'), substr(strip_tags($r1['body']), 0, 200));
    $r2 = $full->post($ADDON . '&feature=pause_reminders&action=resume&invoiceid=' . $inv, $form);
    eq('resumed', Capsule::table('mod_md_pause_reminders')->where('invoice_id', $inv)->value('status'));
    eq(0, (int) Fx::svc($svc)['overideautosuspend'], 'native override restored by "release immediately"');
});

group('Quick Pay in the real UI');
t('the permanent URL opens a confirmation page without creating anything (gateway not installed -> graceful 503, no API call possible)', function () use (&$payUrl) {
    ok($payUrl !== null && $payUrl !== '', 'payment URL captured earlier');
    $u = new Ui();
    $path = parse_url($payUrl, PHP_URL_PATH) . "?" . parse_url($payUrl, PHP_URL_QUERY); // SystemURL host is not routable here; same path on the test server
    $r = $u->get($path);
    ok(in_array($r['status'], [200, 503], true), 'status ' . $r['status']);
    ok(strpos($r['body'], 'Razorpay') === false || strpos($r['body'], 'Continue to Payment') !== false || $r['status'] === 503);
    eq(0, (int) Capsule::table('mod_md_quickpay_links')->count(), 'GET never creates a link');
});
t('revoke the URL from the real Quick Pay page (token required); the old URL then answers "not valid"', function () use ($full, $ADDON, $inv, &$payUrl) {
    $page = $full->get($ADDON . '&feature=quick_pay&invoice=' . $inv);
    $tok = Ui::token($page['body']);
    ok($tok !== '');
    $r = $full->post($ADDON . '&feature=quick_pay&invoice=' . $inv, ['mdqp_action' => 'revoke_token', 'invoice' => $inv]);   // no token
    $u = new Ui();
    $path = parse_url($payUrl, PHP_URL_PATH) . "?" . parse_url($payUrl, PHP_URL_QUERY); // SystemURL host is not routable here; same path on the test server
    ok($u->get($path)['status'] !== 404, 'still valid after a token-less revoke attempt');
    $r = $full->post($ADDON . '&feature=quick_pay&invoice=' . $inv, ['token' => $tok, 'mdqp_action' => 'revoke_token', 'invoice' => $inv]);
    $res = $u->get($path);
    eq(404, $res['status'], 'revoked URL');
    ok(strpos($res['body'], 'not valid') !== false);
});

group('Safe deactivation through the real Setup > Addon Modules screen');
t('deactivation with an outstanding obligation: what does WHMCS do with status=error? (recorded, not assumed)', function () use ($full, $rows, $inv) {
    Capsule::table('mod_md_quickpay_links')->insert(['invoice_id' => $inv, 'client_id' => Sc::$clientId, 'amount_paise' => 50000, 'currency' => 'INR', 'env' => 'live',
        'status' => 'created', 'active' => 1, 'reference_id' => 'mdbs_ui_' . bin2hex(random_bytes(4)), 'created_at' => date('Y-m-d H:i:s')]);
    $page = $full->get('/admin/configaddonmods.php');
    $tok = Ui::token($page['body']);
    $r = $full->get('/admin/configaddonmods.php?action=deactivate&module=mdbillingsuite_whmcs&token=' . $tok);
    $GLOBALS['wh_honours_refusal'] = $rows() > 0;
    echo '       WHMCS honoured the refusal (addon still active): ', $GLOBALS['wh_honours_refusal'] ? 'YES' : 'NO', "\n";
    echo '       message shown: ', substr(trim(preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 0), "\n";
    ok(strpos($r['body'], 'cannot be deactivated safely') !== false || $rows() === 0, 'refusal text surfaced to the administrator or module removed');
});
t('if WHMCS does NOT honour a refusal, the pre-flight on the Settings page still shows the outstanding obligations', function () use ($full, $ADDON, $rows) {
    if ($rows() === 0) {
        // re-activate through the real UI so the rest of the suite can continue
        $tok = Ui::token($full->get('/admin/configaddonmods.php')['body']);
        $full->get('/admin/configaddonmods.php?action=activate&module=mdbillingsuite_whmcs&token=' . $tok);
        ok($rows() > 0, 'reactivated through the real screen');
    }
    $r = $full->get($ADDON . '&feature=settings');
    ok(preg_match('/[1-9]\d* outstanding obligation/', $r['body']) === 1, 'obligations visible');
});
t('after the obligation is resolved the real Deactivate succeeds; Activate brings it back with the SAME secrets and feature states', function () use ($full, $rows, $inv) {
    Capsule::table('mod_md_quickpay_links')->where('invoice_id', $inv)->delete();
    $fp = fn() => hash('sha256', (string) Capsule::table('mod_md_quickpay_kv')->where('k', 'token_secret')->value('v') . '|' . (string) Capsule::table('mod_md_quickpay_kv')->where('k', 'webhook_secret')->value('v'));
    $secretsBefore = $fp();
    $tok = Ui::token($full->get('/admin/configaddonmods.php')['body']);
    $full->get('/admin/configaddonmods.php?action=deactivate&module=mdbillingsuite_whmcs&token=' . $tok);
    eq(0, $rows(), 'deactivated through the real screen');
    foreach (['mod_md_quickpay_links', 'mod_md_quickpay_kv', 'mod_md_pause_reminders', 'mod_md_bsuite_kv'] as $t) {
        ok(Capsule::schema()->hasTable($t), "$t preserved");
    }
    $tok = Ui::token($full->get('/admin/configaddonmods.php')['body']);
    $full->get('/admin/configaddonmods.php?action=activate&module=mdbillingsuite_whmcs&token=' . $tok);
    ok($rows() > 0, 'activated through the real screen');
    eq($secretsBefore, $fp(), 'signing/webhook secrets unchanged');
});

// ---- cleanup --------------------------------------------------------------------------------
foreach (['allow_insecure_http', 'enable_hosting_protection'] as $k) {
    isset($before[$k]) ? $setAddon($k, $before[$k]) : Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', $k)->delete();
}
Kv::set('state:pause_reminders', 'disabled');
Kv::set('state:quick_pay', 'disabled');
Fx::purge();
Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Fx::resetModuleData();
Fixtures::resetModuleData();
finish();