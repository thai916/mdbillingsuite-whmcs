<?php
/**
 * UNIT + MOCKED-API tests. No WHMCS, no database, no network.
 *
 *   php tests/unit/run.php
 */

define('MDBS_QP_LIB', true);
define('MDBS_VERSION', '0.1.0');

$lib = dirname(__DIR__, 3) . '/modules/addons/mdbillingsuite_whmcs/features/quick_pay/lib/';
require __DIR__ . '/harness.php';
foreach (['Money', 'Security', 'Decision', 'Razorpay'] as $f) {
    require $lib . $f . '.php';
}
// Links.php only needs its pure helpers here (WHMCS classes are referenced lazily).
require $lib . 'Support.php';
require $lib . 'Settings.php';
require $lib . 'Links.php';

use MdBillingSuite\QuickPay\ApiResult;
use MdBillingSuite\QuickPay\Credentials;
use MdBillingSuite\QuickPay\CurlTransport;
use MdBillingSuite\QuickPay\Eligibility;
use MdBillingSuite\QuickPay\LinkService;
use MdBillingSuite\QuickPay\Money;
use MdBillingSuite\QuickPay\PaymentDecision;
use MdBillingSuite\QuickPay\RazorpayClient;
use MdBillingSuite\QuickPay\Security;
use MdBillingSuite\QuickPay\Transport;
use MdBillingSuite\QuickPay\TransportResult;

// ---------------------------------------------------------------------------------------------
group('Money (decimal-safe paise)');

t('parses plain decimals', function () {
    eq(123450, Money::toPaise('1234.50'));
    eq(123450, Money::toPaise('1234.5'));
    eq(123400, Money::toPaise('1234'));
    eq(5, Money::toPaise('0.05'));
    eq(1, Money::toPaise('0.01'));
});
t('is exact where binary floats are not (0.1+0.2, 19.99, 1.005)', function () {
    eq(1999, Money::toPaise('19.99'));
    eq(30, Money::toPaise('0.30'));
    // 1.005 is not representable in 2 dp: it must be rejected, never silently rounded
    throws(InvalidArgumentException::class, fn() => Money::toPaise('1.005'));
});
t('accepts trailing zeros beyond 2 dp, rejects real sub-paise', function () {
    eq(1050, Money::toPaise('10.5000'));
    throws(InvalidArgumentException::class, fn() => Money::toPaise('10.501'));
});
t('rejects garbage', function () {
    foreach (['', 'abc', '1e5', '1,000.00', '--1', '1.2.3', ' ', 'NaN', '1 000'] as $bad) {
        throws(InvalidArgumentException::class, fn() => Money::toPaise($bad), $bad);
    }
});
t('negative balances are representable (credit)', function () {
    eq(-250, Money::toPaise('-2.50'));
});
t('fromPaise formats exactly', function () {
    eq('1234.50', Money::fromPaise(123450));
    eq('0.05', Money::fromPaise(5));
    eq('0.00', Money::fromPaise(0));
    eq('-2.50', Money::fromPaise(-250));
    eq('99999999999.99', Money::fromPaise(9999999999999));
});
t('round trip for every paise 0..20000', function () {
    for ($p = 0; $p <= 20000; $p++) {
        eq($p, Money::toPaise(Money::fromPaise($p)));
    }
});
t('display uses grouping', function () {
    eq('INR 1,234,567.89', Money::display(123456789));
    eq('INR 0.05', Money::display(5));
});
t('float input is normalised textually, never multiplied', function () {
    eq(1999, Money::toPaise(19.99));
    eq(30, Money::toPaise(0.1 + 0.2));
});

// ---------------------------------------------------------------------------------------------
group('Tokens, CSRF, signatures, URLs');

t('token is deterministic and 43 url-safe chars', function () {
    $a = Security::deriveToken('secret-A', 10, 3, 'seed1');
    eq($a, Security::deriveToken('secret-A', 10, 3, 'seed1'));
    eq(43, strlen($a));
    ok(Security::isTokenShape($a));
});
t('token is bound to invoice, owner, seed and secret', function () {
    $base = Security::deriveToken('secret-A', 10, 3, 'seed1');
    ok($base !== Security::deriveToken('secret-A', 11, 3, 'seed1'), 'invoice');
    ok($base !== Security::deriveToken('secret-A', 10, 4, 'seed1'), 'owner');
    ok($base !== Security::deriveToken('secret-A', 10, 3, 'seed2'), 'seed');
    ok($base !== Security::deriveToken('secret-B', 10, 3, 'seed1'), 'secret');
});
t('token fields cannot be shifted across the delimiter', function () {
    ok(Security::deriveToken('s', 1, 23, 'x') !== Security::deriveToken('s', 12, 3, 'x'));
});
t('token shape rejects junk', function () {
    foreach (['', 'short', str_repeat('a', 44), str_repeat('a', 42) . '+', null, 123, [], str_repeat('a', 42) . "\n"] as $bad) {
        ok(!Security::isTokenShape($bad));
    }
});
t('subkeys are domain separated', function () {
    ok(Security::subkey('s', 'token') !== Security::subkey('s', 'csrf'));
});
t('csrf valid within ttl, bound to token hash', function () {
    $c = Security::csrfIssue('sec', 'hashA', 1000000000);
    ok(Security::csrfVerify('sec', 'hashA', $c, 1000000100));
    ok(!Security::csrfVerify('sec', 'hashB', $c, 1000000100), 'other token');
    ok(!Security::csrfVerify('other', 'hashA', $c, 1000000100), 'other secret');
});
t('csrf expires and rejects tampering', function () {
    $c = Security::csrfIssue('sec', 'hashA', 1000000000);
    ok(!Security::csrfVerify('sec', 'hashA', $c, 1000000000 + Security::CSRF_TTL + 1), 'expired');
    [$exp, $mac] = explode('.', $c);
    ok(!Security::csrfVerify('sec', 'hashA', ($exp + 99999) . '.' . $mac, 1000000100), 'extended expiry');
    ok(!Security::csrfVerify('sec', 'hashA', '', 1000000100));
    ok(!Security::csrfVerify('sec', 'hashA', null, 1000000100));
    ok(!Security::csrfVerify('sec', 'hashA', 'garbage', 1000000100));
});
t('webhook signature matches an independently computed HMAC-SHA256', function () {
    // vector produced with .NET HMACSHA256, not PHP
    $body = '{"event":"payment_link.paid","n":1}';
    $sig = '1740ebe3752db37a324c6ba8d40ee3bf93c4debc0dc924bec981d7a3c57d5052';
    ok(Security::webhookSignatureValid($body, $sig, 'unit-test-secret'));
    ok(Security::webhookSignatureValid($body, strtoupper($sig), 'unit-test-secret'), 'hex case');
});
t('webhook signature rejects wrong body/secret/empty/missing', function () {
    $sig = '1740ebe3752db37a324c6ba8d40ee3bf93c4debc0dc924bec981d7a3c57d5052';
    ok(!Security::webhookSignatureValid('{"event":"payment_link.paid","n":2}', $sig, 'unit-test-secret'), 'body changed');
    ok(!Security::webhookSignatureValid('{"event":"payment_link.paid","n":1}', $sig, 'other'), 'secret');
    ok(!Security::webhookSignatureValid('{"event":"payment_link.paid","n":1}', '', 'unit-test-secret'), 'empty');
    ok(!Security::webhookSignatureValid('{"event":"payment_link.paid","n":1}', null, 'unit-test-secret'), 'null');
    ok(!Security::webhookSignatureValid('{"event":"payment_link.paid","n":1}', $sig, ''), 'empty secret');
    ok(!Security::webhookSignatureValid(' {"event":"payment_link.paid","n":1}', $sig, 'unit-test-secret'), 'whitespace');
});
t('redirect allow-list accepts only https Razorpay hosts', function () {
    foreach (['https://rzp.io/i/abc123', 'https://rzp.io/rzp/twH5w1Y', 'https://razorpay.com/x', 'https://pages.razorpay.com/pl_x'] as $u) {
        eq($u, Security::validRazorpayUrl($u), $u);
    }
});
t('redirect allow-list rejects look-alikes and unsafe forms', function () {
    foreach ([
        'http://rzp.io/i/abc', 'https://evil.com/?u=https://rzp.io', 'https://rzp.io.evil.com/x', 'https://evilrzp.io/x',
        'https://notrazorpay.com/x', 'https://razorpay.com.evil.io/x', 'https://user:pw@rzp.io/x', 'https://rzp.io:8443/x',
        '//rzp.io/x', 'javascript:alert(1)', "https://rzp.io/x\r\nSet-Cookie: a=b", 'https://rzp.io/a b', 'https://rzp.io\\@evil.com/', '', null, 5,
        'https://rzp.io@evil.com/', str_repeat('a', 300),
    ] as $u) {
        eq(null, Security::validRazorpayUrl($u), var_export($u, true));
    }
});
t('html escaping', function () {
    eq('&lt;script&gt;&quot;&#039;&amp;', Security::e('<script>"\'&'));
});

// ---------------------------------------------------------------------------------------------
group('Invoice eligibility');

$inv = fn(array $o = []) => array_merge(['found' => true, 'status' => 'Unpaid', 'paymentMethod' => 'razorpay', 'currency' => 'INR', 'balancePaise' => 50000], $o);

t('unpaid INR razorpay invoice is payable', fn() => eq(Eligibility::OK, Eligibility::check($inv(), 'razorpay')));
t('unpaid invoice past due stays payable (status is still Unpaid)', fn() => eq(Eligibility::OK, Eligibility::check($inv(['dueDate' => '2001-01-01']), 'razorpay')));
t('paid invoice', fn() => eq(Eligibility::PAID, Eligibility::check($inv(['status' => 'Paid']), 'razorpay')));
t('cancelled/refunded/draft/collections/pending are not payable', function () use ($inv) {
    foreach (['Cancelled', 'Refunded', 'Draft', 'Collections', 'Payment Pending', 'Deleted', ''] as $s) {
        eq(Eligibility::NOT_PAYABLE, Eligibility::check($inv(['status' => $s]), 'razorpay'), $s);
    }
});
t('other gateway', fn() => eq(Eligibility::WRONG_GATEWAY, Eligibility::check($inv(['paymentMethod' => 'banktransfer']), 'razorpay')));
t('non-INR currency (client currency, not system default)', function () use ($inv) {
    foreach (['USD', 'EUR', ''] as $c) {
        eq(Eligibility::CURRENCY, Eligibility::check($inv(['currency' => $c]), 'razorpay'), $c);
    }
});
t('zero / negative balance', function () use ($inv) {
    eq(Eligibility::NO_BALANCE, Eligibility::check($inv(['balancePaise' => 0]), 'razorpay'));
    eq(Eligibility::NO_BALANCE, Eligibility::check($inv(['balancePaise' => -100]), 'razorpay'));
});
t('missing invoice', fn() => eq(Eligibility::NOT_FOUND, Eligibility::check(['found' => false], 'razorpay')));

// ---------------------------------------------------------------------------------------------
group('Payment decision (ledger -> WHMCS)');

$base = function (array $o = []) {
    $d = [
        'linkEnv' => 'live', 'currentEnv' => 'live', 'applyTestPayments' => false, 'invoiceId' => 7, 'linkClientId' => 3,
        'linkAmountPaise' => 50000, 'linkCurrency' => 'INR', 'capturedPaise' => 50000, 'capturedCurrency' => 'INR',
        'invoice' => ['found' => true, 'userId' => 3, 'status' => 'Unpaid', 'currency' => 'INR', 'balancePaise' => 50000],
        'existingTxn' => null,
    ];
    foreach ($o as $k => $v) {
        $d[$k] = is_array($v) && isset($d[$k]) && is_array($d[$k]) && $k === 'invoice' ? array_merge($d[$k], $v) : $v;
    }
    return $d;
};
$act = fn(array $in) => PaymentDecision::decide($in)[0];

t('exact payment is applied', fn() => eq('apply', $act($base())));
t('payment below balance (late fee added later) is applied for the captured amount', fn() =>
    eq('apply', $act($base(['invoice' => ['balancePaise' => 60000]]))));
t('overpayment (invoice reduced meanwhile) is preserved for review, not applied', fn() =>
    eq('review', $act($base(['invoice' => ['balancePaise' => 30000]]))));
t('invoice already paid -> review', fn() => eq('review', $act($base(['invoice' => ['status' => 'Paid', 'balancePaise' => 0]]))));
t('invoice cancelled/refunded -> review', function () use ($base, $act) {
    foreach (['Cancelled', 'Refunded', 'Draft'] as $s) {
        eq('review', $act($base(['invoice' => ['status' => $s]])), $s);
    }
});
t('invoice deleted -> review', fn() => eq('review', $act($base(['invoice' => ['found' => false]]))));
t('invoice moved to another client -> review', fn() => eq('review', $act($base(['invoice' => ['userId' => 9]]))));
t('invoice currency changed -> review', fn() => eq('review', $act($base(['invoice' => ['currency' => 'USD']]))));
t('captured currency not INR -> review', fn() => eq('review', $act($base(['capturedCurrency' => 'USD']))));
t('captured amount differs from link amount -> review', fn() =>
    eq('review', $act($base(['capturedPaise' => 40000, 'invoice' => ['balancePaise' => 50000]]))));
t('zero captured -> review', fn() => eq('review', $act($base(['capturedPaise' => 0]))));
t('test-mode payment is only recorded by default', fn() =>
    eq('test_record', $act($base(['linkEnv' => 'test', 'currentEnv' => 'test']))));
t('test-mode payment applied only when explicitly allowed (sandbox)', fn() =>
    eq('apply', $act($base(['linkEnv' => 'test', 'currentEnv' => 'test', 'applyTestPayments' => true]))));
t('test payment under LIVE keys never touches accounting', fn() =>
    eq('review', $act($base(['linkEnv' => 'test', 'currentEnv' => 'live', 'applyTestPayments' => true]))));
t('live payment under TEST keys never touches accounting', fn() =>
    eq('review', $act($base(['linkEnv' => 'live', 'currentEnv' => 'test']))));
t('unknown current env (gateway unavailable) is refused', fn() =>
    eq('review', $act($base(['currentEnv' => 'unknown']))));
t('existing identical WHMCS transaction -> treated as already reconciled', fn() =>
    eq('external', $act($base(['existingTxn' => ['invoiceId' => 7, 'amountPaise' => 50000]]))));
t('existing transaction with same id but other invoice -> review (not blindly "done")', fn() =>
    eq('review', $act($base(['existingTxn' => ['invoiceId' => 8, 'amountPaise' => 50000]]))));
t('existing transaction with same id but other amount -> review', fn() =>
    eq('review', $act($base(['existingTxn' => ['invoiceId' => 7, 'amountPaise' => 49999]]))));
t('every decision carries a reason', function () use ($base) {
    foreach ([$base(), $base(['capturedPaise' => 0]), $base(['linkEnv' => 'test', 'currentEnv' => 'test'])] as $in) {
        ok(PaymentDecision::decide($in)[1] !== '');
    }
});

// ---------------------------------------------------------------------------------------------
group('Razorpay payload (mocked API tier)');

t('create payload follows the PRD', function () {
    $p = RazorpayClient::buildCreatePayload(123450, 'mdqpl_ab12cd_9', 'Invoice #INV-7', 1900000000, 7);
    eq(123450, $p['amount']);
    eq('INR', $p['currency']);
    eq(false, $p['accept_partial']);
    eq('mdqpl_ab12cd_9', $p['reference_id']);
    eq('Invoice #INV-7', $p['description']);
    eq(1900000000, $p['expire_by']);
    eq(['sms' => false, 'email' => false], $p['notify']);
    eq(false, $p['reminder_enable']);
    eq(['md_qp' => '1', 'md_qp_invoice_id' => '7'], $p['notes']);
});
t('payload never uses the official module\'s whmcs_order_id note and sends no customer data', function () {
    $json = json_encode(RazorpayClient::buildCreatePayload(100, 'r', 'd', 1, 5));
    ok(strpos($json, 'whmcs_order_id') === false);
    ok(strpos($json, 'customer') === false);
    ok(strpos($json, 'callback') === false);
});
t('amount is an integer (never a float)', function () {
    ok(is_int(RazorpayClient::buildCreatePayload(100, 'r', 'd', 1, 5)['amount']));
});
t('references fit Razorpay\'s 40 character limit', function () {
    ok(strlen('mdqpl_ab12cd_' . PHP_INT_MAX) <= 40);
});

class FakeTransport implements Transport
{
    public array $calls = [];
    public $next;
    public function __construct($next)
    {
        $this->next = $next;
    }
    public function send(string $method, string $url, ?array $json, Credentials $c): TransportResult
    {
        $this->calls[] = [$method, $url, $json];
        return $this->next instanceof Closure ? ($this->next)($method, $url, $json) : $this->next;
    }
}
$creds = new Credentials('rzp_test_ABCDEFGH1234', 'topsecretvalue');
$mk = fn($result) => [new RazorpayClient($ft = new FakeTransport($result), $creds), $ft];

t('credentials hide the secret in dumps and strings', function () use ($creds) {
    $dump = print_r($creds, true) . var_export((string) $creds, true);
    ok(strpos($dump, 'topsecretvalue') === false, 'secret leaked: ' . $dump);
    eq('test', $creds->env());
    eq('live', (new Credentials('rzp_live_X1', 's'))->env());
});
t('requests go to api.razorpay.com/v1 with the right verbs and paths', function () use ($mk) {
    [$c, $ft] = $mk(new TransportResult(200, ['id' => 'x']));
    $c->createLink(['amount' => 100]);
    $c->fetchLink('plink_ABC123');
    $c->cancelLink('plink_ABC123');
    $c->findLinkByReference('mdqpl_x_1');
    $c->fetchPayment('pay_ABC123');
    $c->fetchOrderPayments('order_ABC123');
    eq(['POST', 'https://api.razorpay.com/v1/payment_links'], array_slice($ft->calls[0], 0, 2));
    eq(['GET', 'https://api.razorpay.com/v1/payment_links/plink_ABC123'], array_slice($ft->calls[1], 0, 2));
    eq(['POST', 'https://api.razorpay.com/v1/payment_links/plink_ABC123/cancel'], array_slice($ft->calls[2], 0, 2));
    eq(['GET', 'https://api.razorpay.com/v1/payment_links?reference_id=mdqpl_x_1'], array_slice($ft->calls[3], 0, 2));
    eq(['GET', 'https://api.razorpay.com/v1/payments/pay_ABC123'], array_slice($ft->calls[4], 0, 2));
    eq(['GET', 'https://api.razorpay.com/v1/orders/order_ABC123/payments'], array_slice($ft->calls[5], 0, 2));
});
t('ids are url-encoded (no path injection)', function () use ($mk) {
    [$c, $ft] = $mk(new TransportResult(200, []));
    $c->fetchLink('plink_x/../../v1/payments');
    ok(strpos($ft->calls[0][1], '/../') === false, $ft->calls[0][1]);
});
t('200 -> ok with data', function () use ($mk) {
    [$c] = $mk(new TransportResult(200, ['id' => 'plink_1', 'short_url' => 'https://rzp.io/i/a']));
    $r = $c->createLink([]);
    ok($r->ok());
    eq('plink_1', $r->data['id']);
});
t('timeout/connect failure on a WRITE is ambiguous (never blindly retried)', function () use ($mk) {
    foreach (['timeout', 'connect', 'ssl', 'other'] as $e) {
        [$c] = $mk(new TransportResult(0, null, $e));
        eq('ambiguous', $c->createLink([])->kind, $e);
        eq('ambiguous', $c->cancelLink('plink_1')->kind, $e);
    }
});
t('network failure on a READ is transient', function () use ($mk) {
    [$c] = $mk(new TransportResult(0, null, 'timeout'));
    eq('transient', $c->fetchLink('plink_1')->kind);
    eq('transient', $c->fetchPayment('pay_1')->kind);
});
t('5xx and 429 are ambiguous for writes / transient for reads', function () use ($mk) {
    foreach ([500, 502, 503, 429] as $s) {
        [$c] = $mk(new TransportResult($s, ['error' => ['description' => 'x']]));
        eq('ambiguous', $c->createLink([])->kind, (string) $s);
        eq('transient', $c->fetchLink('plink_1')->kind, (string) $s);
    }
});
t('2xx with an unparseable body on a write is ambiguous (the link may exist)', function () use ($mk) {
    [$c] = $mk(new TransportResult(200, null));
    eq('ambiguous', $c->createLink([])->kind);
});
t('duplicate reference_id is recognised', function () use ($mk) {
    [$c] = $mk(new TransportResult(400, ['error' => ['description' => 'Payment link creation with reference ID already attempted']]));
    eq('duplicate_reference', $c->createLink([])->kind);
});
t('cancelling a paid/cancelled link maps to already_final', function () use ($mk) {
    [$c] = $mk(new TransportResult(400, ['error' => ['description' => 'Payment link can not be cancelled in paid state']]));
    eq('already_final', $c->cancelLink('plink_1')->kind);
});
t('auth failure, 404 and other 4xx', function () use ($mk) {
    eq('auth', $mk(new TransportResult(401, ['error' => ['description' => 'The api key provided is invalid']]))[0]->createLink([])->kind);
    eq('not_found', $mk(new TransportResult(404, null))[0]->fetchLink('plink_1')->kind);
    eq('rejected', $mk(new TransportResult(400, ['error' => ['description' => 'amount: invalid']]))[0]->createLink([])->kind);
});
t('error messages are truncated and never contain credentials', function () use ($mk) {
    [$c] = $mk(new TransportResult(400, ['error' => ['description' => str_repeat('A', 1000)]]));
    ok(strlen($c->createLink([])->message) <= 200);
    [$c] = $mk(new TransportResult(401, ['error' => ['description' => 'bad key topsecretvalue']]));
    ok(strpos($c->createLink([])->message, 'topsecretvalue') === false);
});
t('the real cURL transport refuses any host other than api.razorpay.com (no network used)', function () use ($creds) {
    $r = (new CurlTransport())->send('GET', 'https://evil.example.com/v1/payments/pay_1', null, $creds);
    eq('other', $r->error);
    $r = (new CurlTransport())->send('GET', 'http://api.razorpay.com/v1/payments/pay_1', null, $creds);
    eq('other', $r->error, 'plain http refused');
});

// ---------------------------------------------------------------------------------------------
group('Link scheduling helpers');

t('backoff grows and is capped at 24h', function () {
    eq(600, LinkService::backoff(0));
    eq(1800, LinkService::backoff(1));
    eq(86400, LinkService::backoff(4));
    eq(86400, LinkService::backoff(999));
    eq(600, LinkService::backoff(-5));
});
t('non-terminal statuses are exactly the live ones', function () {
    eq(['creating', 'created', 'uncertain', 'cancel_pending', 'partially_paid'], LinkService::NON_TERMINAL);
});

finish();
