<?php
/** WHMCS RUNTIME: EmailPreSend / EmailTplMergeFields via WHMCS's own hook dispatcher; tokens; eligibility. */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\HookHandlers;
use MdBillingSuite\QuickPay\Security;
use MdBillingSuite\QuickPay\Services;
use MdBillingSuite\QuickPay\Settings;
use MdBillingSuite\QuickPay\TokenService;
use WHMCS\Database\Capsule;

// The addon must already be activated (with WHMCS's cached hook list) BEFORE this process boots,
// because WHMCS reads that list at init. tests/run-runtime.ps1 activates it in a prior process.
if (\WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    fwrite(STDERR, "Addon not activated before boot; run tests/run-runtime.ps1\n");
    exit(2);
}

/** Run WHMCS's real hook chain and return the merged md_payment_url (null when no hook supplied it). */
$viaWhmcs = function (string $template, int $relid) {
    $responses = run_hook('EmailPreSend', ['messagename' => $template, 'relid' => $relid, 'mergefields' => []]);
    foreach ((array) $responses as $r) {
        if (is_array($r) && array_key_exists('md_payment_url', $r)) {
            return $r['md_payment_url'];
        }
    }
    return null;
};

Sc::fresh();
$inv = Sc::invoice('1234.50');
$tplNames = ['Invoice Created', 'Invoice Payment Reminder', 'First Invoice Overdue Notice', 'Second Invoice Overdue Notice', 'Third Invoice Overdue Notice'];

group('hooks.php is loaded by WHMCS for the active addon');
t('EmailPreSend dispatched by WHMCS reaches MD Quick Pay', function () use ($viaWhmcs, $inv) {
    $u = $viaWhmcs('Invoice Created', $inv);
    ok(is_string($u) && $u !== '', 'merge field supplied through run_hook: ' . var_export($u, true));
});

group('{$md_payment_url} for invoice emails');
foreach ($tplNames as $tpl) {
    t("$tpl -> permanent URL (via WHMCS hook dispatcher)", function () use ($viaWhmcs, $tpl, $inv) {
        $u = $viaWhmcs($tpl, $inv);
        ok(strpos($u, 'http://whmcs8.test/modules/addons/mdbillingsuite_whmcs/pay.php?token=') === 0, $u);
        $token = substr($u, strpos($u, 'token=') + 6);
        ok(Security::isTokenShape($token), 'token shape');
        $ref = TokenService::resolve($token);
        eq($inv, $ref['invoice_id']);
        eq(Sc::$clientId, $ref['client_id']);
    });
}
t('URL is built from the configured System URL, never from request headers', function () use ($inv) {
    $_SERVER['HTTP_HOST'] = 'attacker.example';
    $_SERVER['HTTP_X_FORWARDED_HOST'] = 'attacker.example';
    $r = HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => $inv, 'mergefields' => []]);
    unset($_SERVER['HTTP_HOST'], $_SERVER['HTTP_X_FORWARDED_HOST']);
    ok(strpos($r['md_payment_url'], 'attacker') === false && strpos($r['md_payment_url'], 'whmcs8.test') !== false);
});
t('repeated reminders yield the identical URL (permanent) and never call Razorpay', function () use ($inv) {
    $a = HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => $inv]);
    for ($i = 0; $i < 5; $i++) {
        $b = HookHandlers::emailPreSend(['messagename' => 'Invoice Payment Reminder', 'relid' => $inv]);
        eq($a['md_payment_url'], $b['md_payment_url']);
    }
    eq(0, Sc::apiCalls(), 'no Razorpay API call during email send');
    eq(0, Capsule::table('mod_md_quickpay_links')->count(), 'no payment link created by sending email');
});
t('different invoices get different tokens', function () use ($inv) {
    $other = Sc::invoice('10.00');
    $a = HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => $inv])['md_payment_url'];
    $b = HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => $other])['md_payment_url'];
    ok($a !== $b);
});
t('URL survives an invoice amount change (late fee / credit) unchanged', function () use ($inv) {
    $before = HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => $inv])['md_payment_url'];
    localAPI('AddCredit', ['clientid' => Sc::$clientId, 'description' => 'mdqp test', 'amount' => '100.00']);
    localAPI('ApplyCredit', ['invoiceid' => $inv, 'amount' => '100.00']);
    localAPI('UpdateInvoice', ['invoiceid' => $inv, 'newitemdescription' => ['Late fee'], 'newitemamount' => ['25.00'], 'newitemtaxed' => [0]]);
    eq('1159.50', Sc::inv($inv)['balancePaise'] === 115950 ? '1159.50' : (string) Sc::inv($inv)['balancePaise'], 'balance after credit + late fee');
    $after = HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => $inv])['md_payment_url'];
    eq($before, $after);
});

group('Only eligible invoices get a URL');
$empty = ['md_payment_url' => ''];
$send = fn(int $id, string $tpl = 'Invoice Created') => HookHandlers::emailPreSend(['messagename' => $tpl, 'relid' => $id, 'mergefields' => []]);
t('non-invoice templates are left alone (no key added)', function () use ($send, $inv) {
    eq([], $send($inv, 'Hosting Account Welcome Email'));
    eq([], $send($inv, 'Support Ticket Opened'));
    eq([], $send($inv, 'No Such Template'));
});
t('relid 0 / unknown invoice -> nothing supplied or empty', function () use ($send, $empty) {
    eq([], $send(0));
    eq($empty, $send(987654321));
});
t('paid invoice -> empty', function () use ($send, $empty) {
    $i = Sc::invoice('5.00');
    localAPI('AddInvoicePayment', ['invoiceid' => $i, 'transid' => 'pay_MDQPT' . $i, 'gateway' => 'razorpay', 'date' => date('Y-m-d H:i:s')]);
    eq('Paid', Sc::inv($i)['status']);
    eq($empty, $send($i));
});
t('cancelled invoice -> empty', function () use ($send, $empty) {
    $i = Sc::invoice('5.00');
    localAPI('UpdateInvoice', ['invoiceid' => $i, 'status' => 'Cancelled']);
    eq($empty, $send($i));
});
t('invoice using another payment method -> empty', function () use ($send, $empty) {
    eq($empty, $send(Sc::invoice('5.00', 'banktransfer')));
});
t('client whose currency is not INR -> empty (client currency, not the system default)', function () use ($send, $empty) {
    $usd = Fixtures::newClient('USD');
    $i = Fixtures::newInvoice($usd, '5.00', 'razorpay');
    eq($empty, $send($i));
    Fixtures::deleteClient($usd);
});
t('partially paid invoice is eligible and uses the remaining balance', function () use ($send) {
    $i = Sc::invoice('300.00');
    localAPI('AddInvoicePayment', ['invoiceid' => $i, 'transid' => 'pay_MDQPP' . $i, 'gateway' => 'razorpay', 'date' => date('Y-m-d H:i:s'), 'amount' => '120.00']);
    eq('Unpaid', Sc::inv($i)['status']);
    eq(18000, Sc::inv($i)['balancePaise']);
    ok($send($i)['md_payment_url'] !== '');
});
t('an unpaid invoice that is PAST DUE stays eligible', function () use ($send) {
    $i = Fixtures::newInvoice(Sc::$clientId, '75.00', 'razorpay', ['date' => date('Y-m-d', time() - 86400 * 40), 'duedate' => date('Y-m-d', time() - 86400 * 20)]);
    eq('Unpaid', Sc::inv($i)['status'], 'WHMCS keeps overdue invoices as Unpaid');
    ok($send($i)['md_payment_url'] !== '');
});
t('module disabled -> empty (no new URLs while disabled)', function () use ($send, $inv, $empty) {
    Fixtures::setSetting('enabled', '');
    eq($empty, $send($inv));
    Fixtures::setSetting('enabled', 'on');
});
t('Razorpay gateway unavailable -> empty', function () use ($send, $inv, $empty) {
    Sc::$cfg->active = false;
    eq($empty, $send($inv));
    Sc::$cfg->active = true;
});
t('TEST keys are refused unless explicitly allowed', function () use ($send, $inv, $empty) {
    Sc::$cfg->env = 'test';
    eq($empty, $send($inv));
    Fixtures::setSetting('allow_test_keys', 'on');
    ok($send($inv)['md_payment_url'] !== '');
    Fixtures::setSetting('allow_test_keys', '');
    Sc::$cfg->env = 'live';
});
t('HTTPS is required for payment URLs unless the dev override is ticked', function () use ($send, $inv, $empty) {
    Fixtures::setSetting('allow_insecure_http', '');
    eq($empty, $send($inv), 'System URL is http:// locally -> refuse');
    Fixtures::setSetting('allow_insecure_http', 'on');
    ok($send($inv)['md_payment_url'] !== '');
});
t('any internal error yields an empty field and never an exception (email still sends)', function () use ($inv, $empty) {
    $broken = new class implements MdBillingSuite\QuickPay\GatewayConfig {
        public function moduleName(): string { throw new RuntimeException('boom'); }
        public function credentials(): ?MdBillingSuite\QuickPay\Credentials { throw new RuntimeException('boom'); }
        public function unavailableReason(): string { return ''; }
    };
    Services::override('gatewayConfig', $broken);
    $r = HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => $inv]);
    Services::override('gatewayConfig', Sc::$cfg);
    eq($empty, $r);
});

group('Revocation and ownership (tokens)');
$inv2 = Sc::invoice('99.00');
$url = HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => $inv2])['md_payment_url'];
$token = substr($url, strpos($url, 'token=') + 6);
t('token validates', fn() => ok(TokenService::resolve($token) !== null));
t('garbage / truncated / extended / wrong-case tokens do not validate', function () use ($token) {
    foreach (['', 'x', substr($token, 1), $token . 'A', strtoupper($token) === $token ? strtolower($token) : strtoupper($token), str_repeat('A', 43), null, [], 12345] as $bad) {
        eq(null, TokenService::resolve($bad), var_export($bad, true));
    }
});
t('revoked token stops working and is NOT silently re-issued by later emails', function () use ($inv2, $token) {
    ok(TokenService::revoke($inv2));
    eq(null, TokenService::resolve($token));
    eq(['md_payment_url' => ''], HookHandlers::emailPreSend(['messagename' => 'Invoice Payment Reminder', 'relid' => $inv2]));
    eq('revoked', TokenService::status($inv2));
});
t('regenerating issues a new URL and the old one stays dead', function () use ($inv2, $token) {
    $new = TokenService::regenerate($inv2, Sc::$clientId);
    ok($new !== null && $new !== $token);
    ok(TokenService::resolve($new) !== null);
    eq(null, TokenService::resolve($token));
    eq('active', TokenService::status($inv2));
});
t('token never grants access to a different invoice', function () use ($inv, $inv2) {
    $a = TokenService::resolve(TokenService::tokenFor($inv, Sc::$clientId));
    $b = TokenService::resolve(TokenService::tokenFor($inv2, Sc::$clientId));
    ok($a['invoice_id'] !== $b['invoice_id']);
});
t('moving the invoice to another client invalidates the old URL', function () use ($inv) {
    $tok = TokenService::tokenFor($inv, Sc::$clientId);
    $other = Fixtures::newClient('INR');
    Capsule::table('tblinvoices')->where('id', $inv)->update(['userid' => $other]);
    eq(null, TokenService::resolve($tok), 'old token dead as soon as the owner changes');
    $newTok = TokenService::tokenFor($inv, $other);
    ok($newTok !== null && $newTok !== $tok);
    ok(TokenService::resolve($newTok) !== null);
    eq(null, TokenService::resolve($tok));
    Capsule::table('tblinvoices')->where('id', $inv)->update(['userid' => Sc::$clientId]);
    Fixtures::deleteClient($other);
});
t('token store never contains the raw token', function () use ($inv) {
    $tok = TokenService::tokenFor($inv, Sc::$clientId);
    $dump = json_encode(Capsule::table('mod_md_quickpay_tokens')->get()->all());
    ok(strpos($dump, $tok) === false, 'only hash + seed are stored');
});

group('Visitor address used for rate limiting');
t('proxy headers are IGNORED by default (they are client-controlled)', function () {
    $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
    $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.9';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 198.51.100.8';
    Settings::flush();
    eq('203.0.113.5', MdBillingSuite\QuickPay\RateLimiter::clientBucket());
});
t('behind a trusted proxy the selected header is used, only when it is a valid IP', function () {
    Fixtures::setSetting('ip_source', 'cf-connecting-ip');
    eq('198.51.100.9', MdBillingSuite\QuickPay\RateLimiter::clientBucket());
    $_SERVER['HTTP_CF_CONNECTING_IP'] = 'not-an-ip';
    eq('203.0.113.5', MdBillingSuite\QuickPay\RateLimiter::clientBucket(), 'invalid value falls back to the socket address');
    Fixtures::setSetting('ip_source', 'x-forwarded-for');
    eq('198.51.100.8', MdBillingSuite\QuickPay\RateLimiter::clientBucket(), 'last entry (added by our proxy), not the spoofable first one');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:db8::1';
    eq('2001:db8::1', MdBillingSuite\QuickPay\RateLimiter::clientBucket());
    Fixtures::setSetting('ip_source', 'bogus');
    eq('203.0.113.5', MdBillingSuite\QuickPay\RateLimiter::clientBucket(), 'unknown setting value is ignored');
    Fixtures::setSetting('ip_source', 'remote_addr');
    unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR']);
});

group('EmailTplMergeFields (template editor)');
t('lists the field for invoice templates only', function () {
    ok(array_key_exists('md_payment_url', HookHandlers::emailTplMergeFields(['type' => 'invoice'])));
    eq([], HookHandlers::emailTplMergeFields(['type' => 'general']));
    eq([], HookHandlers::emailTplMergeFields(['type' => 'product']));
    $viaWhmcs = run_hook('EmailTplMergeFields', ['type' => 'invoice']);
    $found = false;
    foreach ((array) $viaWhmcs as $r) {
        $found = $found || (is_array($r) && array_key_exists('md_payment_url', $r));
    }
    ok($found, 'reaches the editor through the WHMCS dispatcher');
});

group('Documented email snippet renders (Smarty)');
$snippet = <<<'TPL'
{if $md_payment_url}
<p style="margin: 20px 0;">
    <a style="background-color: #3395ff; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 4px; font-weight: bold; display: inline-block;" href="{$md_payment_url}">
        Pay Online (UPI, Netbanking, Credit/Debit Card)
    </a>
</p>
{/if}
TPL;
t('button appears with a URL and disappears without one', function () use ($snippet, $inv) {
    if (!class_exists('Smarty')) {
        echo "       (Smarty class not loadable in CLI; skipped)\n";
        return;
    }
    $render = function (array $vars) use ($snippet) {
        $s = new Smarty();
        $s->setCompileDir(sys_get_temp_dir());
        foreach ($vars as $k => $v) {
            $s->assign($k, $v);
        }
        return $s->fetch('eval:' . $snippet);
    };
    $url = HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => $inv])['md_payment_url'];
    $with = $render(['md_payment_url' => $url]);
    ok(strpos($with, 'href="' . $url . '"') !== false && strpos($with, 'Pay Online') !== false, 'button rendered');
    $without = trim($render(['md_payment_url' => '']));
    eq('', $without, 'nothing rendered when the field is empty');
});

Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->whereNotIn('setting', ['version', 'access'])->delete();
Settings::flush();
finish();
