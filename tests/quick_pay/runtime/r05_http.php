<?php
/**
 * WHMCS RUNTIME over real HTTP: the shipped pay.php and webhook.php, served by PHP's built-in server.
 *  - mocked instance  : test router injects MockRazorpay + MockGatewayConfig
 *  - production-like  : NO router, NO doubles - proves the shipped endpoints cannot be fed mock data
 */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\Security;
use MdBillingSuite\QuickPay\Services;
use MdBillingSuite\QuickPay\Settings;
use MdBillingSuite\QuickPay\TokenService;
use WHMCS\Database\Capsule;

if (\WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    fwrite(STDERR, "Addon not activated before boot; run tests/run-runtime.ps1\n");
    exit(2);
}

function http(string $method, string $url, array $o = []): array
{
    $ch = curl_init($url);
    $headers = $o['headers'] ?? [];
    $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 40];
    if ($method === 'HEAD') {
        $opts[CURLOPT_NOBODY] = true;
    }
    if (isset($o['form'])) {
        $opts[CURLOPT_POSTFIELDS] = http_build_query($o['form']);
    }
    if (isset($o['body'])) {
        $opts[CURLOPT_POSTFIELDS] = $o['body'];
        $headers[] = 'Content-Type: application/json';
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $raw = (string) curl_exec($ch);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $h = [];
    foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $h[strtolower(trim($k))] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $h, 'body' => substr($raw, $size)];
}

function startServer(int $port, ?string $router, array $env): array
{
    $cmd = [PHP_BINARY, '-c', (string) php_ini_loaded_file(), '-S', "127.0.0.1:$port", '-t', MDQP_WHMCS_ROOT];
    if ($router !== null) {
        $cmd[] = $router;
    }
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . "/mdqp_srv_$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/mdqp_srv_$port.err", 'w']], $pipes, MDQP_WHMCS_ROOT, array_merge(getenv(), $env));
    for ($i = 0; $i < 80; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $e, $es, 0.2);
        if ($s) {
            fclose($s);
            return [$p, $pipes];
        }
        usleep(150000);
    }
    throw new RuntimeException("server on $port did not start");
}

function stopServer(array $srv): void
{
    $st = proc_get_status($srv[0]);
    if (!empty($st['pid'])) {
        exec('taskkill /F /T /PID ' . (int) $st['pid'] . ' >NUL 2>&1');
    }
    @proc_close($srv[0]);
}

$cfgFile = tempnam(sys_get_temp_dir(), 'mdqp_cfg');
$state = tempnam(sys_get_temp_dir(), 'mdqp_state');
file_put_contents($state, '');
$setCfg = fn(array $c) => file_put_contents($cfgFile, json_encode(array_merge(['env' => 'live', 'active' => true, 'state' => $state, 'unreachable' => 0], $c)));
$setCfg([]);
$srv = startServer(8191, __DIR__ . '/http_router.php', ['MDQP_ROUTER_CFG' => $cfgFile, 'MDQP_WHMCS_ROOT' => MDQP_WHMCS_ROOT]);
$base = 'http://127.0.0.1:8191/modules/addons/mdbillingsuite_whmcs';

Sc::fresh();
Sc::$rzp->stateFile = $state;           // the parent shares the mocked Razorpay with the server
$resetHits = fn() => Capsule::table('mod_md_quickpay_hits')->delete();
$tokenUrl = function (int $inv) use ($base) {
    $tok = TokenService::tokenFor($inv, Sc::$clientId);
    return [$tok, "$base/pay.php?token=" . rawurlencode($tok)];
};
$csrfFrom = function (string $html) {
    preg_match('/name="csrf" value="([^"]+)"/', $html, $m);
    return $m[1] ?? '';
};
$linkCount = fn(int $inv) => Capsule::table('mod_md_quickpay_links')->where('invoice_id', $inv)->count();

// ---------------------------------------------------------------------------------------------
group('Guest page: confirmation first (email scanners / link previews)');
$resetHits();
$inv = Sc::invoice('500.00');
[$tok, $url] = $tokenUrl($inv);
t('GET shows a confirmation page: invoice number, amount and a Continue button; nothing is created', function () use ($url, $inv, $linkCount) {
    $r = http('GET', $url);
    eq(200, $r['status']);
    ok(strpos($r['body'], 'Pay invoice #' . $inv) !== false, 'invoice number');
    ok(strpos($r['body'], 'INR 500.00') !== false, 'amount');
    ok(strpos($r['body'], 'Continue to Payment') !== false);
    ok(preg_match('/<form method="post"/', $r['body']) === 1);
    eq(0, $linkCount($inv), 'GET never creates a link');
    eq(0, count(Sc::$rzp->links), 'GET never calls Razorpay');
});
t('security headers on every guest response', function () use ($url) {
    $h = http('GET', $url)['headers'];
    ok(strpos($h['cache-control'] ?? '', 'no-store') !== false, 'no-store');
    eq('no-referrer', $h['referrer-policy'] ?? null);
    ok(strpos($h['x-robots-tag'] ?? '', 'noindex') !== false);
    eq('nosniff', $h['x-content-type-options'] ?? null);
    eq('DENY', $h['x-frame-options'] ?? null);
    ok(strpos($h['content-security-policy'] ?? '', "default-src 'none'") !== false);
    ok(strpos($h['content-type'] ?? '', 'text/html') !== false);
});
t('the page leaks no credentials, no client details and loads nothing external', function () use ($url) {
    $b = http('GET', $url)['body'];
    foreach (['rzp_', 'mock-not-a-real-secret', 'MDQP', 'Test', '@example.invalid', 'http://', 'https://', '<script', '<iframe'] as $needle) {
        ok(stripos($b, $needle) === false, "found '$needle'");
    }
});
t('a scanner hammering the link (GET/HEAD x6) still creates nothing', function () use ($url, $inv, $linkCount) {
    for ($i = 0; $i < 3; $i++) {
        eq(200, http('GET', $url)['status']);
        eq(200, http('HEAD', $url)['status']);
    }
    eq(0, $linkCount($inv));
});
t('invoice number is HTML-escaped', function () use ($url, $inv) {
    Capsule::table('tblinvoices')->where('id', $inv)->update(['invoicenum' => '<script>alert(1)</script>']);
    $b = http('GET', $url)['body'];
    Capsule::table('tblinvoices')->where('id', $inv)->update(['invoicenum' => '']);
    ok(strpos($b, '<script>alert') === false && strpos($b, '&lt;script&gt;') !== false);
});
t('unsupported methods -> 405', function () use ($url) {
    foreach (['PUT', 'DELETE', 'OPTIONS'] as $m) {
        eq(405, http($m, $url)['status'], $m);
    }
});

// ---------------------------------------------------------------------------------------------
group('POST: CSRF-protected creation, then redirect to Razorpay');
$resetHits();
t('POST without a CSRF value is refused and creates nothing', function () use ($url, $tok, $inv, $linkCount) {
    $r = http('POST', $url, ['form' => ['token' => $tok]]);
    eq(400, $r['status']);
    eq(0, $linkCount($inv));
});
t('POST with a forged / foreign / expired CSRF value is refused', function () use ($url, $tok, $inv, $linkCount, $csrfFrom) {
    $secret = MdBillingSuite\QuickPay\Secrets::get('token_secret');
    $hash = Security::tokenHash($tok);
    $cases = [
        'garbage' => 'abc.def',
        'other token' => Security::csrfIssue($secret, Security::tokenHash(str_repeat('A', 43))),
        'wrong secret' => Security::csrfIssue('not-the-secret', $hash),
        'expired' => Security::csrfIssue($secret, $hash, time() - 4000),
    ];
    foreach ($cases as $name => $csrf) {
        eq(400, http('POST', $url, ['form' => ['token' => $tok, 'csrf' => $csrf]])['status'], $name);
    }
    eq(0, $linkCount($inv));
});
t('a POST carrying a token that does not match the URL token is refused', function () use ($url, $tok, $csrfFrom) {
    $csrf = $csrfFrom(http('GET', $url)['body']);
    eq(404, http('POST', $url, ['form' => ['token' => str_repeat('B', 43), 'csrf' => $csrf]])['status']);
});
t('valid POST -> 303 to the Razorpay hosted page, exactly one link; client-supplied amount/currency/invoice are ignored', function () use ($url, $tok, $inv, $linkCount, $csrfFrom) {
    $csrf = $csrfFrom(http('GET', $url)['body']);
    $r = http('POST', $url, ['form' => ['token' => $tok, 'csrf' => $csrf, 'amount' => '1', 'currency' => 'USD', 'invoice' => '1', 'invoiceid' => '1', 'balance' => '0.01']]);
    eq(303, $r['status'], substr($r['body'], 0, 300));
    ok(preg_match('#^https://rzp\.io/rzp/[A-Za-z0-9]+$#', $r['headers']['location'] ?? '') === 1, $r['headers']['location'] ?? '(none)');
    ok(strpos($r['headers']['cache-control'] ?? '', 'no-store') !== false);
    eq('no-referrer', $r['headers']['referrer-policy'] ?? null);
    eq(1, $linkCount($inv));
    $row = Capsule::table('mod_md_quickpay_links')->where('invoice_id', $inv)->first();
    eq(50000, (int) $row->amount_paise, 'amount comes from WHMCS only');
    eq($inv, (int) $row->invoice_id);
});
t('clicking again reuses the same Razorpay link', function () use ($url, $tok, $inv, $linkCount, $csrfFrom) {
    $first = Capsule::table('mod_md_quickpay_links')->where('invoice_id', $inv)->value('short_url');
    $csrf = $csrfFrom(http('GET', $url)['body']);
    $r = http('POST', $url, ['form' => ['token' => $tok, 'csrf' => $csrf]]);
    eq(303, $r['status']);
    eq($first, $r['headers']['location']);
    eq(1, $linkCount($inv));
});
t('the invoice amount changes -> the permanent URL still works and now pays the new balance', function () use ($url, $tok, $inv, $csrfFrom) {
    localAPI('AddCredit', ['clientid' => Sc::$clientId, 'description' => 'mdqp', 'amount' => '100.00']);
    localAPI('ApplyCredit', ['invoiceid' => $inv, 'amount' => '100.00']);
    $page = http('GET', $url)['body'];
    ok(strpos($page, 'INR 400.00') !== false, 'page shows the new balance');
    $r = http('POST', $url, ['form' => ['token' => $tok, 'csrf' => $csrfFrom($page)]]);
    eq(303, $r['status'], substr($r['body'], 0, 200));
    eq(40000, (int) Capsule::table('mod_md_quickpay_links')->where('invoice_id', $inv)->where('active', 1)->value('amount_paise'));
});

// ---------------------------------------------------------------------------------------------
group('Invalid, revoked and unusable links');
$resetHits();
t('invalid token -> 404 with a generic message', function () use ($base) {
    $r = http('GET', "$base/pay.php?token=" . str_repeat('x', 43));
    eq(404, $r['status']);
    ok(strpos($r['body'], 'This payment link is not valid.') !== false);
    eq(404, http('GET', "$base/pay.php")['status'], 'missing token');
    eq(404, http('GET', "$base/pay.php?token[]=a")['status'], 'array token');
    eq(404, http('GET', "$base/pay.php?token=" . urlencode("' OR 1=1 --"))['status'], 'sql-ish token');
});
t('revoked token looks exactly like an invalid one (no oracle)', function () {
    $i = Sc::invoice('60.00');
    $tok = TokenService::tokenFor($i, Sc::$clientId);
    $ok = http('GET', 'http://127.0.0.1:8191/modules/addons/mdbillingsuite_whmcs/pay.php?token=' . rawurlencode($tok));
    eq(200, $ok['status']);
    TokenService::revoke($i);
    $r = http('GET', 'http://127.0.0.1:8191/modules/addons/mdbillingsuite_whmcs/pay.php?token=' . rawurlencode($tok));
    $bad = http('GET', 'http://127.0.0.1:8191/modules/addons/mdbillingsuite_whmcs/pay.php?token=' . str_repeat('x', 43));
    eq(404, $r['status']);
    eq($bad['body'], $r['body'], 'same body');
});
t('paid invoice -> the exact required message (GET and POST)', function () use ($csrfFrom) {
    $i = Sc::invoice('70.00');
    $tok = TokenService::tokenFor($i, Sc::$clientId);
    $u = 'http://127.0.0.1:8191/modules/addons/mdbillingsuite_whmcs/pay.php?token=' . rawurlencode($tok);
    $csrf = $csrfFrom(http('GET', $u)['body']);
    localAPI('AddInvoicePayment', ['invoiceid' => $i, 'transid' => 'MDQP-PAIDHTTP-' . $i, 'gateway' => 'banktransfer', 'date' => date('Y-m-d H:i:s')]);
    foreach ([http('GET', $u), http('POST', $u, ['form' => ['token' => $tok, 'csrf' => $csrf]])] as $r) {
        eq(200, $r['status']);
        ok(strpos($r['body'], 'This invoice has already been paid. No further payment is required.') !== false);
    }
    eq(0, Capsule::table('mod_md_quickpay_links')->where('invoice_id', $i)->count());
});
t('cancelled / other gateway / non-INR invoices get a generic message and leak nothing', function () {
    $mk = function ($inv, $client = null) {
        return 'http://127.0.0.1:8191/modules/addons/mdbillingsuite_whmcs/pay.php?token=' . rawurlencode(TokenService::tokenFor($inv, $client ?? Sc::$clientId));
    };
    $canc = Sc::invoice('88.00');
    $bank = Sc::invoice('88.00', 'banktransfer');
    $usdClient = Fixtures::newClient('USD');
    $usd = Fixtures::newInvoice($usdClient, '88.00', 'razorpay');
    $urls = [$mk($canc), $mk($bank), $mk($usd, $usdClient)];
    localAPI('UpdateInvoice', ['invoiceid' => $canc, 'status' => 'Cancelled']);
    foreach ($urls as $u) {
        $r = http('GET', $u);
        eq(200, $r['status']);
        ok(strpos($r['body'], 'cannot be paid through this link') !== false, $r['body']);
        ok(strpos($r['body'], '88.00') === false, 'no amount leaked');
        ok(strpos($r['body'], 'Continue to Payment') === false);
    }
    Fixtures::deleteClient($usdClient);
});
t('module disabled / gateway unavailable -> 503, not a crash', function () use ($url, $setCfg) {
    Fixtures::setSetting('enabled', '');
    $r = http('GET', $url);
    Fixtures::setSetting('enabled', 'on');
    eq(503, $r['status']);
    ok(strpos($r['body'], 'temporarily unavailable') !== false);
    $setCfg(['active' => false]);
    eq(503, http('GET', $url)['status']);
    $setCfg([]);
});
t('Razorpay timing out during POST -> 503 with Retry-After, no second link', function () use ($setCfg, $csrfFrom) {
    $i = Sc::invoice('91.00');
    $tok = TokenService::tokenFor($i, Sc::$clientId);
    $u = 'http://127.0.0.1:8191/modules/addons/mdbillingsuite_whmcs/pay.php?token=' . rawurlencode($tok);
    $csrf = $csrfFrom(http('GET', $u)['body']);
    $setCfg(['unreachable' => 50]);
    $r = http('POST', $u, ['form' => ['token' => $tok, 'csrf' => $csrf]]);
    $setCfg([]);
    eq(503, $r['status']);
    ok(isset($r['headers']['retry-after']));
    ok(Capsule::table('mod_md_quickpay_links')->where('invoice_id', $i)->where('active', 1)->count() <= 1);
});

// ---------------------------------------------------------------------------------------------
group('Rate limiting');
$resetHits();
t('repeated invalid tokens from one address are throttled (429)', function () use ($base) {
    $codes = [];
    for ($n = 0; $n < 26; $n++) {
        $codes[] = http('GET', "$base/pay.php?token=" . str_repeat(chr(97 + $n % 26), 43))['status'];
    }
    eq(20, count(array_filter($codes, fn($c) => $c === 404)), json_encode($codes));
    ok(in_array(429, $codes, true));
    ok(http('GET', "$base/pay.php?token=" . str_repeat('z', 43))['status'] === 429);
});
$resetHits();
t('repeated link creation per token is throttled', function () use ($csrfFrom) {
    $i = Sc::invoice('92.00');
    $tok = TokenService::tokenFor($i, Sc::$clientId);
    $u = 'http://127.0.0.1:8191/modules/addons/mdbillingsuite_whmcs/pay.php?token=' . rawurlencode($tok);
    $csrf = $csrfFrom(http('GET', $u)['body']);
    $codes = [];
    for ($n = 0; $n < 13; $n++) {
        $codes[] = http('POST', $u, ['form' => ['token' => $tok, 'csrf' => $csrf]])['status'];
    }
    eq(10, count(array_filter($codes, fn($c) => $c === 303)), json_encode($codes));
    ok(in_array(429, $codes, true));
});
$resetHits();

// ---------------------------------------------------------------------------------------------
group('Webhook over real HTTP (status codes)');
$i = Sc::invoice('120.00');
[$wLink] = Sc::liveLink($i);
Sc::$rzp->persist();
$wPid = Sc::$rzp->pay($wLink->rzp_link_id);
$body = Sc::$rzp->webhookBody('payment_link.paid', $wLink->rzp_link_id, $wPid);
$secret = MdBillingSuite\QuickPay\Secrets::get('webhook_secret');
$sign = fn(string $b) => hash_hmac('sha256', $b, $secret);
$hook = "$base/webhook.php";
t('GET -> 405', fn() => eq(405, http('GET', $hook)['status']));
t('missing / wrong / tampered signature -> 401 and nothing happens', function () use ($hook, $body, $sign, $wPid) {
    eq(401, http('POST', $hook, ['body' => $body])['status']);
    eq(401, http('POST', $hook, ['body' => $body, 'headers' => ['X-Razorpay-Signature: ' . str_repeat('a', 64)]])['status']);
    eq(401, http('POST', $hook, ['body' => $body . ' ', 'headers' => ['X-Razorpay-Signature: ' . $sign($body)]])['status']);
    eq(0, Capsule::table('tblaccounts')->where('transid', $wPid)->count());
});
t('valid signature, invalid JSON -> 400; oversized -> 413', function () use ($hook, $sign) {
    $b = 'definitely not json';
    eq(400, http('POST', $hook, ['body' => $b, 'headers' => ['X-Razorpay-Signature: ' . $sign($b)]])['status']);
    $big = json_encode(['event' => 'x', 'pad' => str_repeat('A', 1048600)]);
    eq(413, http('POST', $hook, ['body' => $big, 'headers' => ['X-Razorpay-Signature: ' . $sign($big)]])['status']);
});
t('unrelated payment link -> 200 ignored', function () use ($hook, $sign) {
    $b = json_encode(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_UNRELATED999']]]]);
    $r = http('POST', $hook, ['body' => $b, 'headers' => ['X-Razorpay-Signature: ' . $sign($b)]]);
    eq(200, $r['status']);
    eq('ignored', json_decode($r['body'], true)['status']);
});
t('Razorpay unreachable while verifying -> 503 (Razorpay will redeliver), nothing booked', function () use ($hook, $body, $sign, $setCfg, $wPid) {
    $setCfg(['unreachable' => 50]);
    $r = http('POST', $hook, ['body' => $body, 'headers' => ['X-Razorpay-Signature: ' . $sign($body)]]);
    $setCfg([]);
    eq(503, $r['status']);
    eq('retry', json_decode($r['body'], true)['status']);
    eq(0, Capsule::table('tblaccounts')->where('transid', $wPid)->count());
});
t('valid signed event -> 200, payment verified and booked, invoice Paid; duplicate -> 200 and still one entry', function () use ($hook, $body, $sign, $wPid, $i) {
    $hdr = ['X-Razorpay-Signature: ' . $sign($body)];
    $r = http('POST', $hook, ['body' => $body, 'headers' => $hdr]);
    eq(200, $r['status'], $r['body']);
    eq('ok', json_decode($r['body'], true)['status']);
    eq(200, http('POST', $hook, ['body' => $body, 'headers' => $hdr])['status']);
    eq(1, Capsule::table('tblaccounts')->where('transid', $wPid)->count());
    eq('Paid', Sc::inv($i)['status']);
});
t('webhook responses never contain credentials or internal detail', function () use ($hook, $body, $sign) {
    $r = http('POST', $hook, ['body' => $body, 'headers' => ['X-Razorpay-Signature: ' . $sign($body)]]);
    ok(strlen($r['body']) < 100, $r['body']);
    ok(stripos($r['body'], 'rzp_') === false && stripos($r['body'], 'secret') === false);
});

stopServer($srv);

// ---------------------------------------------------------------------------------------------
group('Production-like instance: shipped endpoints, NO test doubles (amendment C)');
$prod = startServer(8192, null, ['MDQP_WHMCS_ROOT' => MDQP_WHMCS_ROOT]);
$pbase = 'http://127.0.0.1:8192/modules/addons/mdbillingsuite_whmcs';
$resetHits();
$pi = Sc::invoice('210.00');
$ptok = TokenService::tokenFor($pi, Sc::$clientId);
t('without injected doubles the official Razorpay gateway is simply "not available" (module not installed here)', function () use ($pbase, $ptok, $pi) {
    $r = http('GET', "$pbase/pay.php?token=" . rawurlencode($ptok));
    eq(503, $r['status']);
    eq(0, Capsule::table('mod_md_quickpay_links')->where('invoice_id', $pi)->count());
});
t('a webhook for one of our links is NOT processed with mocked data: 503, no ledger row, no accounting', function () use ($pbase, $pi) {
    $linkRid = 'plink_PRODCHECK0001';
    Capsule::table('mod_md_quickpay_links')->insert(['invoice_id' => $pi, 'client_id' => Sc::$clientId, 'rzp_link_id' => $linkRid, 'rzp_order_id' => 'order_PRODCHECK1',
        'reference_id' => 'prodcheck_1', 'short_url' => 'https://rzp.io/rzp/x', 'amount_paise' => 21000, 'currency' => 'INR', 'env' => 'live', 'status' => 'created', 'active' => 1]);
    $b = json_encode(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => $linkRid, 'status' => 'paid']], 'payment' => ['entity' => ['id' => 'pay_PRODCHECK0001', 'amount' => 21000, 'status' => 'captured']]]]);
    $sig = hash_hmac('sha256', $b, MdBillingSuite\QuickPay\Secrets::get('webhook_secret'));
    $r = http('POST', "$pbase/webhook.php", ['body' => $b, 'headers' => ['X-Razorpay-Signature: ' . $sig]]);
    eq(503, $r['status']);
    eq('gateway_unavailable', json_decode($r['body'], true)['status']);
    eq(0, Capsule::table('mod_md_quickpay_payments')->where('rzp_payment_id', 'pay_PRODCHECK0001')->count());
    eq(0, Capsule::table('tblaccounts')->where('transid', 'pay_PRODCHECK0001')->count());
});
t('and a webhook signed with ANY other secret is rejected before anything else', function () use ($pbase) {
    $b = '{"event":"payment_link.paid"}';
    eq(401, http('POST', "$pbase/webhook.php", ['body' => $b, 'headers' => ['X-Razorpay-Signature: ' . hash_hmac('sha256', $b, 'mock')]])['status']);
});
stopServer($prod);
t('the test seam is closed in a normal process: Services::override() throws without MDBS_TESTING', function () {
    $p = proc_open([PHP_BINARY, '-c', (string) php_ini_loaded_file(), __DIR__ . '/probe_no_testing.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, MDQP_WHMCS_ROOT);
    $out = stream_get_contents($pipes[1]);
    proc_close($p);
    ok(strpos($out, 'BLOCKED') !== false && strpos($out, 'ACCEPTED') === false, $out);
    ok(strpos($out, 'MdBillingSuite\QuickPay\\WhmcsGatewayConfig') !== false, 'production gateway adapter in use');
    ok(strpos($out, 'MdBillingSuite\QuickPay\\CurlTransport') !== false, 'production transport in use');
});
t('the distributable tree contains no mock/test files', function () {
    $dir = dirname(__DIR__, 3) . '/modules/addons/mdbillingsuite_whmcs';
    $bad = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $src = $f->isFile() && preg_match('/\.(php|md)$/', $f->getFilename()) ? (string) file_get_contents($f->getPathname()) : '';
        if (preg_match('/class\s+Mock(Razorpay|GatewayConfig)|FakeTransport/', $src)) {
            $bad[] = $f->getPathname();
        }
    }
    eq([], $bad);
});

@unlink($cfgFile);
@unlink($state);
Sc::fresh();
Fixtures::resetModuleData();
Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->whereNotIn('setting', ['version', 'access'])->delete();
Settings::flush();
finish();
