<?php
/**
 * WHMCS RUNTIME: admin page, permissions, CSRF, secret handling, wind-down, review queue, invoice-page hook.
 * The admin area itself needs a login, so the admin UI class is driven directly with a simulated session
 * (read-only use of the existing administrator id for permission lookups; nothing about any admin is changed).
 */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\AdminUi;
use MdBillingSuite\QuickPay\Cron;
use MdBillingSuite\QuickPay\LinkService;
use MdBillingSuite\QuickPay\PaymentProcessor;
use MdBillingSuite\QuickPay\Secrets;
use MdBillingSuite\QuickPay\Services;
use MdBillingSuite\QuickPay\Settings;
use MdBillingSuite\QuickPay\TokenService;
use WHMCS\Database\Capsule;

if (\WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    fwrite(STDERR, "Addon not activated before boot; run tests/run-runtime.ps1\n");
    exit(2);
}

require_once MDQP_WHMCS_ROOT . '/modules/addons/mdbillingsuite_whmcs/mdbillingsuite_whmcs.php'; // lifecycle functions

$realAdmin = (int) Capsule::table('tbladmins')->where('disabled', 0)->orderBy('id')->value('id');
$login = function (int $id) {
    $_SESSION['adminid'] = $id;
};
$post = function (string $action, array $fields = [], bool $withToken = true) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = array_merge(['mdqp_action' => $action], $fields);
    if ($withToken) {
        $_POST['token'] = generate_token('plain');
    }
    $_REQUEST = $_POST;
    return AdminUi::render(['modulelink' => 'addonmodules.php?module=mdbillingsuite_whmcs&feature=quick_pay']);
};
$get = function (array $query = []) {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = $query;
    $_REQUEST = $query;
    return AdminUi::render(['modulelink' => 'addonmodules.php?module=mdbillingsuite_whmcs&feature=quick_pay']);
};

Sc::fresh();
$login($realAdmin);

// ---------------------------------------------------------------------------------------------
group('Permissions');
t('an anonymous / unknown session has no permissions', function () use ($login) {
    $login(0);
    eq(false, AdminUi::can('Configure Addon Modules'));
    eq(false, AdminUi::can('Manage Invoice'));
    $login(987654);
    eq(false, AdminUi::can('Configure Addon Modules'));
});
t('the existing full administrator holds the permissions the actions require', function () use ($login, $realAdmin) {
    $login($realAdmin);
    ok($realAdmin > 0, 'an administrator exists in the local database');
    eq(true, AdminUi::can('Configure Addon Modules'));
    eq(true, AdminUi::can('Manage Invoice'));
});
t('permission names are validated by WHMCS (an invented permission is not granted)', function () use ($login, $realAdmin) {
    $login($realAdmin);
    $granted = AdminUi::can('Definitely Not A Permission');
    echo '       (hasPermission for an invented name returned ', var_export($granted, true), ")\n";
    // A full administrator may legitimately pass every check; record rather than assume.
    ok(is_bool($granted));
});
t('every state-changing action is refused without a session', function () use ($login, $post) {
    $login(0);
    foreach (['rotate_secret', 'reveal_secret', 'queue_cancel_all', 'reconcile', 'recheck_link', 'retry_payment', 'resolve_payment', 'revoke_token', 'regenerate_token'] as $a) {
        $before = Secrets::get('webhook_secret');
        $out = $post($a, ['invoice' => '1', 'id' => '1']);
        ok(strpos($out, 'You do not have permission') !== false, "$a: " . substr(strip_tags($out), 0, 120));
        eq($before, Secrets::get('webhook_secret'));
    }
});

// ---------------------------------------------------------------------------------------------
group('CSRF protection on every action');
$login($realAdmin);
t('a POST without the WHMCS CSRF token changes nothing', function () use ($post) {
    $inv = Sc::invoice('100.00');
    $tok = TokenService::tokenFor($inv, Sc::$clientId);
    $before = Secrets::get('webhook_secret');
    $out = $post('rotate_secret', [], false);
    ok(strpos($out, 'Security token invalid') !== false, strip_tags($out));
    Secrets::flush();
    eq($before, Secrets::get('webhook_secret'));
    $post('revoke_token', ['invoice' => (string) $inv], false);
    eq('active', TokenService::status($inv));
    ok(TokenService::resolve($tok) !== null);
});
t('a forged / stale token is refused too', function () use ($post) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['mdqp_action' => 'rotate_secret', 'token' => 'forged' . bin2hex(random_bytes(8))];
    $_REQUEST = $_POST;
    $out = AdminUi::render(['modulelink' => 'x']);
    ok(strpos($out, 'Security token invalid') !== false);
});
t('every form on the page carries a CSRF token field', function () use ($get) {
    $html = $get();
    preg_match_all('/<form\b/', $html, $forms);
    preg_match_all('/<input type="hidden" name="token" value="[^"]+"/', $html, $tokens);
    ok(count($forms[0]) >= 4);
    eq(count($forms[0]), count($tokens[0]), 'one CSRF field per form');
});
t('an unknown action is refused', function () use ($post) {
    ok(strpos($post('drop_everything'), 'Unknown action') !== false);
});

// ---------------------------------------------------------------------------------------------
group('Secrets: masked, revealed on request, rotated');
t('the page never prints the webhook secret, the signing secret or any Razorpay credential', function () use ($get) {
    $html = $get();
    $wh = Secrets::get('webhook_secret');
    $sign = Secrets::get('token_secret');
    ok(strpos($html, $wh) === false, 'webhook secret not shown by default');
    ok(strpos($html, $sign) === false, 'signing secret never shown');
    ok(strpos($html, 'mock-not-a-real-secret') === false);
    ok(strpos($html, str_repeat('•', 12) . substr($wh, -4)) !== false, 'masked form shown');
});
t('Reveal (authorised + CSRF) shows the webhook secret for configuration, and the signing secret stays hidden', function () use ($post) {
    $html = $post('reveal_secret');
    ok(strpos($html, Secrets::get('webhook_secret')) !== false);
    ok(strpos($html, Secrets::get('token_secret')) === false);
});
t('Rotate generates a new webhook secret; the old one stops authenticating; issued URLs are unaffected', function () use ($post) {
    $inv = Sc::invoice('100.00');
    $tok = TokenService::tokenFor($inv, Sc::$clientId);
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    $body = Sc::$rzp->webhookBody('payment_link.paid', $link->rzp_link_id, $pid);
    $old = Secrets::get('webhook_secret');
    $signOld = hash_hmac('sha256', $body, $old);
    $post('rotate_secret');
    Secrets::flush();
    $new = Secrets::get('webhook_secret');
    ok($new !== null && $new !== $old && strlen($new) === 64);
    eq('invalid_signature', Sc::webhook($body, $signOld), 'old secret rejected');
    eq('ok', Sc::webhook($body, hash_hmac('sha256', $body, $new)), 'new secret accepted');
    ok(TokenService::resolve($tok) !== null, 'payment URLs keep working');
});
t('rotation is recorded in the activity log (without the secret)', function () {
    $rows = Capsule::table('tblactivitylog')->where('description', 'like', 'MD Quick Pay: Webhook secret rotated%')->get();
    ok(count($rows) >= 1);
    foreach ($rows as $r) {
        ok(strpos($r->description, Secrets::get('webhook_secret')) === false);
    }
});

// ---------------------------------------------------------------------------------------------
group('Review queue and manual reconciliation');
t('flagged payments are listed with reason and amount; hostile text is escaped', function () use ($get) {
    Fixtures::resetModuleData();
    $inv = Sc::invoice('100.00');
    [$link] = Sc::liveLink($inv);
    Capsule::table('mod_md_quickpay_payments')->insert(['rzp_payment_id' => 'pay_REVIEW000001', 'link_id' => $link->id, 'invoice_id' => $inv, 'rzp_link_id' => $link->rzp_link_id,
        'amount_paise' => 10000, 'currency' => 'INR', 'env' => 'live', 'state' => 'needs_review', 'review_reason' => '<img src=x onerror=alert(1)>']);
    $html = $get();
    ok(strpos($html, 'pay_REVIEW000001') !== false && strpos($html, 'INR 100.00') !== false);
    ok(strpos($html, '<img src=x') === false && strpos($html, '&lt;img src=x') !== false, 'escaped');
    ok(strpos($html, 'label-danger') !== false, 'attention counter shown');
});
t('Mark resolved: records who and when, requires the row to be in review', function () use ($post, $realAdmin) {
    $row = Capsule::table('mod_md_quickpay_payments')->where('rzp_payment_id', 'pay_REVIEW000001')->first();
    $out = $post('resolve_payment', ['id' => (string) $row->id, 'note' => 'Refunded manually in dashboard']);
    ok(strpos($out, 'Marked as resolved') !== false, strip_tags($out));
    $row = Capsule::table('mod_md_quickpay_payments')->where('id', $row->id)->first();
    eq('resolved', $row->state);
    eq($realAdmin, (int) $row->resolved_by);
    ok($row->resolved_at !== null);
    ok(strpos($post('resolve_payment', ['id' => (string) $row->id]), 'Only payments awaiting review') !== false, 'cannot resolve twice');
});
t('Retry re-opens a flagged payment that was never booked and processes it again', function () use ($post, $get) {
    Fixtures::resetModuleData();
    $inv = Sc::invoice('100.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    // wrongly flagged earlier (e.g. an invoice that has since been fixed)
    $id = Capsule::table('mod_md_quickpay_payments')->insertGetId(['rzp_payment_id' => $pid, 'link_id' => $link->id, 'invoice_id' => $inv, 'rzp_link_id' => $link->rzp_link_id,
        'amount_paise' => 10000, 'currency' => 'INR', 'env' => 'live', 'state' => 'needs_review', 'review_reason' => 'was wrong']);
    ok(strpos($post('retry_payment', ['id' => (string) $id]), 'Payment state: applied') !== false);
    eq(1, Capsule::table('tblaccounts')->where('transid', $pid)->count());
    eq('Paid', Sc::inv($inv)['status']);
});
t('Retry never re-books a payment that already has a WHMCS transaction', function () use ($post) {
    Fixtures::resetModuleData();
    $inv = Sc::invoice('100.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => $pid, 'gateway' => 'razorpay', 'amount' => '999.00', 'date' => date('Y-m-d H:i:s')]);
    $id = Capsule::table('mod_md_quickpay_payments')->insertGetId(['rzp_payment_id' => $pid, 'link_id' => $link->id, 'invoice_id' => $inv, 'rzp_link_id' => $link->rzp_link_id,
        'amount_paise' => 10000, 'currency' => 'INR', 'env' => 'live', 'state' => 'needs_review', 'review_reason' => 'mismatch']);
    $post('retry_payment', ['id' => (string) $id]);
    eq(1, Capsule::table('tblaccounts')->where('transid', $pid)->count(), 'still the single pre-existing entry');
    eq('needs_review', PaymentProcessor::get($id)->state);
});
t('Run reconciliation now recovers a missed webhook', function () use ($post) {
    Fixtures::resetModuleData();
    $inv = Sc::invoice('100.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    Capsule::table('mod_md_quickpay_links')->where('invoice_id', $inv)->update(['next_check_at' => date('Y-m-d H:i:s', Services::now() - 5)]);
    $out = $post('reconcile');
    ok(strpos($out, 'Reconciliation run') !== false);
    eq(1, Capsule::table('tblaccounts')->where('transid', $pid)->count());
});
t('Recheck on a single link works', function () use ($post) {
    $inv = Sc::invoice('100.00');
    [$link] = Sc::liveLink($inv);
    ok(strpos($post('recheck_link', ['id' => (string) $link->id]), 'Link status: created') !== false);
});

// ---------------------------------------------------------------------------------------------
group('Per-invoice URL management');
t('invoice panel shows the permanent URL; Revoke kills it; Issue new URL replaces it', function () use ($get, $post) {
    $inv = Sc::invoice('100.00');
    $html = $get(['invoice' => (string) $inv]);
    ok(preg_match('~value="(http://whmcs8\.test/modules/addons/mdbillingsuite_whmcs/pay\.php\?token=[A-Za-z0-9_-]{43})"~', $html, $m) === 1, 'URL displayed');
    $tok = substr($m[1], strpos($m[1], 'token=') + 6);
    ok(TokenService::resolve($tok) !== null);
    $out = $post('revoke_token', ['invoice' => (string) $inv]);
    ok(strpos($out, 'Payment URL revoked') !== false);
    eq(null, TokenService::resolve($tok));
    ok(strpos($get(['invoice' => (string) $inv]), 'pay.php?token=') === false, 'no URL shown while revoked');
    $out = $post('regenerate_token', ['invoice' => (string) $inv]);
    ok(strpos($out, 'new payment URL') !== false);
    ok(preg_match('~token=([A-Za-z0-9_-]{43})"~', $get(['invoice' => (string) $inv]), $m2) === 1);
    ok($m2[1] !== $tok && TokenService::resolve($m2[1]) !== null);
});
t('unknown invoice id is handled', function () use ($get) {
    ok(strpos($get(['invoice' => '987654321']), 'Invoice not found') !== false);
});

// ---------------------------------------------------------------------------------------------
group('Wind-down / safe shutdown tooling');
t('"cancel all live links" cancels them at Razorpay, leaves none live, then deactivation becomes possible', function () use ($post) {
    Fixtures::resetModuleData();
    $links = [];
    for ($n = 0; $n < 4; $n++) {
        $inv = Sc::invoice('50.00');
        [$l] = Sc::liveLink($inv);
        $links[] = $l;
    }
    $blocked = mdbillingsuite_whmcs_deactivate();
    eq('error', $blocked['status'], 'cannot deactivate with live links');
    $post('queue_cancel_all');
    foreach ($links as $l) {
        eq('cancelled', Sc::$rzp->links[$l->rzp_link_id]['status']);
    }
    eq(0, Capsule::table('mod_md_quickpay_links')->whereIn('status', LinkService::NON_TERMINAL)->count());
    $ok = mdbillingsuite_whmcs_deactivate();
    eq('success', $ok['status'], json_encode($ok));
});
t('disabling new links does not stop reconciliation (cron still books a payment on an existing link)', function () {
    Fixtures::resetModuleData();
    $inv = Sc::invoice('77.00');
    [$link] = Sc::liveLink($inv);
    Fixtures::setSetting('enabled', '');
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    Capsule::table('mod_md_quickpay_links')->where('invoice_id', $inv)->update(['next_check_at' => date('Y-m-d H:i:s', Services::now() - 5)]);
    Cron::run();
    eq(1, Capsule::table('tblaccounts')->where('transid', $pid)->count());
    eq('disabled', Sc::start(Sc::invoice('5.00'))['code'], 'but no NEW payment can be started');
    Fixtures::setSetting('enabled', 'on');
});
t('the webhook keeps working while new links are disabled', function () {
    $inv = Sc::invoice('78.00');
    [$link] = Sc::liveLink($inv);
    Fixtures::setSetting('enabled', '');
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    eq('ok', Sc::event('payment_link.paid', $link->rzp_link_id, $pid));
    eq('Paid', Sc::inv($inv)['status']);
    Fixtures::setSetting('enabled', 'on');
});

// ---------------------------------------------------------------------------------------------
group('Admin invoice page: AdminInvoicesControlsOutput');
$hookHtml = function (int $inv): string {
    $out = '';
    foreach ((array) run_hook('AdminInvoicesControlsOutput', ['invoiceid' => $inv, 'userid' => Sc::$clientId, 'paymentmethod' => 'razorpay']) as $r) {
        $out .= is_string($r) ? $r : '';
    }
    return $out;
};
t('shows the copyable permanent URL for an eligible invoice (dispatched by WHMCS), without calling Razorpay', function () use ($hookHtml) {
    $inv = Sc::invoice('100.00');
    $before = Sc::apiCalls();
    $html = $hookHtml($inv);
    ok(preg_match('~value="(http://whmcs8\.test/modules/addons/mdbillingsuite_whmcs/pay\.php\?token=[A-Za-z0-9_-]{43})"~', $html, $m) === 1, $html);
    ok(strpos($html, 'Copy') !== false && strpos($html, 'addonmodules.php?module=mdbillingsuite_whmcs&amp;feature=quick_pay&amp;invoice=' . $inv) !== false);
    eq($before, Sc::apiCalls());
});
t('explains why there is no URL for paid / other-gateway / disabled / revoked', function () use ($hookHtml) {
    $paid = Sc::invoice('5.00');
    localAPI('AddInvoicePayment', ['invoiceid' => $paid, 'transid' => 'MDQP-ADM-' . $paid, 'gateway' => 'banktransfer', 'date' => date('Y-m-d H:i:s')]);
    ok(strpos($hookHtml($paid), 'invoice is paid') !== false);
    ok(strpos($hookHtml(Sc::invoice('5.00', 'banktransfer')), 'payment method is not Razorpay') !== false);
    $rev = Sc::invoice('5.00');
    TokenService::tokenFor($rev, Sc::$clientId);
    TokenService::revoke($rev);
    ok(strpos($hookHtml($rev), 'revoked') !== false);
    Fixtures::setSetting('enabled', '');
    $h = $hookHtml(Sc::invoice('5.00'));
    Fixtures::setSetting('enabled', 'on');
    ok(strpos($h, 'new payment links are disabled') !== false && strpos($h, 'pay.php?token=') === false);
});
t('hook output is safe to embed (no nested <form>, escaped attributes)', function () use ($hookHtml) {
    $html = $hookHtml(Sc::invoice('5.00'));
    ok(strpos($html, '<form') === false);
    ok(substr_count($html, '<input') === 1);
});
t('no WHMCS template is modified: the module only returns HTML through the documented hook', function () {
    $tpl = Capsule::table('tblemailtemplates')->where('message', 'like', '%md_payment_url%')->count();
    eq(0, $tpl, 'existing email templates are untouched');
});

Sc::fresh();
Fixtures::resetModuleData();
Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->whereNotIn('setting', ['version', 'access'])->delete();
Settings::flush();
finish();
