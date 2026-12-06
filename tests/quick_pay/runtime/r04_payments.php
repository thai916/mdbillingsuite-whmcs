<?php
/** WHMCS RUNTIME (mocked Razorpay): verified payment reconciliation into real WHMCS accounting. */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\Cron;
use MdBillingSuite\QuickPay\PaymentProcessor;
use MdBillingSuite\QuickPay\Services;
use MdBillingSuite\QuickPay\Settings;
use WHMCS\Database\Capsule;

if (\WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    fwrite(STDERR, "Addon not activated before boot; run tests/run-runtime.ps1\n");
    exit(2);
}

/** @return array{0:int,1:object,2:string} invoice id, link row, razorpay payment id (captured at the mock) */
$paidLink = function (string $amount = '500.00', array $payOpts = [], ?int $payAmount = null) {
    $inv = Sc::invoice($amount);
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id, $payAmount, $payOpts);
    return [$inv, $link, $pid];
};
$deliver = fn(object $link, string $pid, string $event = 'payment_link.paid') => Sc::event($event, $link->rzp_link_id, $pid);
$tx = fn(string $pid) => Capsule::table('tblaccounts')->where('transid', $pid)->get()->all();
$due = fn(int $invoice) => Capsule::table('mod_md_quickpay_links')->where('invoice_id', $invoice)->update(['next_check_at' => date('Y-m-d H:i:s', Services::now() - 5)]);
$activity = fn(string $needle) => Capsule::table('tblactivitylog')->where('description', 'like', '%' . $needle . '%')->count();
$credit = fn() => (string) Capsule::table('tblclients')->where('id', Sc::$clientId)->value('credit');

// ---------------------------------------------------------------------------------------------
group('Successful payment');
Sc::fresh();
t('payment_link.paid -> verified, recorded once in WHMCS, invoice Paid, ledger + link updated', function () use ($paidLink, $deliver, $tx) {
    [$inv, $link, $pid] = $paidLink('500.00');
    eq('ok', $deliver($link, $pid));
    $rows = $tx($pid);
    eq(1, count($rows));
    eq('razorpay', $rows[0]->gateway, 'WHMCS system name, not the display name');
    eq('500.00', $rows[0]->amountin);
    eq('10.00', $rows[0]->fees, 'actual Razorpay fee');
    eq($inv, (int) $rows[0]->invoiceid);
    eq('Paid', Sc::inv($inv)['status']);
    $led = Sc::ledger($pid);
    eq('applied', $led->state);
    eq($pid, $led->whmcs_transid);
    eq(50000, (int) $led->amount_paise);
    eq(1000, (int) $led->fee_paise);
    $l = Sc::link($inv);
    eq('paid', $l->status);
    eq(null, $l->active);
    eq('applied', $l->recon_status);
});
t('our own AddInvoicePayment does not make the invoice hooks cancel/re-queue the very link that was paid', function () use ($paidLink, $deliver) {
    [$inv, $link, $pid] = $paidLink('260.00');
    $deliver($link, $pid);
    eq(0, Sc::$rzp->n('cancel'), 'no cancel call');
    eq('paid', Sc::link($inv)->status);
    eq(null, Sc::link($inv)->cancel_reason);
});
t('the call sequence is exactly: fetch link, fetch payment (independent verification) - nothing else', function () use ($paidLink, $deliver) {
    [$inv, $link, $pid] = $paidLink('90.00');
    Sc::$rzp->routes = [];
    $deliver($link, $pid);
    eq(['fetch_link', 'fetch_payment'], Sc::$rzp->routes);
});
t('actual fee is used; missing or implausible fees are recorded as 0.00', function () use ($paidLink, $deliver, $tx) {
    [, $l1, $p1] = $paidLink('100.00', ['fee' => 1234]);
    $deliver($l1, $p1);
    eq('12.34', $tx($p1)[0]->fees);
    [, $l2, $p2] = $paidLink('100.00', ['fee' => null]);
    $deliver($l2, $p2);
    eq('0.00', $tx($p2)[0]->fees);
    [, $l3, $p3] = $paidLink('100.00', ['fee' => 999999]);
    $deliver($l3, $p3);
    eq('0.00', $tx($p3)[0]->fees);
});
t('payment date is the actual capture time, not "now"', function () use ($paidLink, $deliver, $tx) {
    $when = Services::now() - 5 * 3600;
    [, $l, $p] = $paidLink('100.00', ['created_at' => $when]);
    $deliver($l, $p);
    eq(date('Y-m-d H:i:s', $when), $tx($p)[0]->date);
    eq(date('Y-m-d H:i:s', $when), Sc::ledger($p)->captured_at);
});
t('paise precision survives end to end (1234.57 INR)', function () use ($paidLink, $deliver, $tx) {
    [$inv, $l, $p] = $paidLink('1234.57');
    eq(123457, (int) Sc::link($inv)->amount_paise);
    $deliver($l, $p);
    eq('1234.57', $tx($p)[0]->amountin);
    eq('Paid', Sc::inv($inv)['status']);
});
t('the WHMCS payment confirmation machinery runs (InvoicePaid hook fired exactly once)', function () use ($deliver) {
    $fired = 0;
    add_hook('InvoicePaid', 98, function ($v) use (&$fired) { $fired++; });
    $inv = Sc::invoice('40.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    $deliver($link, $pid);
    eq(1, $fired);
});

// ---------------------------------------------------------------------------------------------
group('Idempotency and concurrency');
t('duplicate webhook deliveries record the payment once', function () use ($paidLink, $deliver, $tx) {
    [, $link, $pid] = $paidLink('120.00');
    for ($i = 0; $i < 4; $i++) {
        eq('ok', $deliver($link, $pid), "delivery $i");
    }
    eq(1, count($tx($pid)));
    eq(1, Capsule::table('mod_md_quickpay_payments')->where('rzp_payment_id', $pid)->count());
});
t('after the first delivery, repeats do not even call Razorpay for the payment again', function () use ($paidLink, $deliver) {
    [, $link, $pid] = $paidLink('120.00');
    $deliver($link, $pid);
    Sc::$rzp->routes = [];
    $deliver($link, $pid);
    eq(0, Sc::$rzp->n('fetch_payment'));
});
t('out-of-order events: cancelled/expired arriving AFTER paid never downgrade the link', function () use ($paidLink, $deliver) {
    [$inv, $link, $pid] = $paidLink('130.00');
    $deliver($link, $pid);
    Sc::event('payment_link.cancelled', $link->rzp_link_id);
    Sc::event('payment_link.expired', $link->rzp_link_id);
    eq('paid', Sc::link($inv)->status);
    eq('Paid', Sc::inv($inv)['status']);
});
t('out-of-order events: "paid" arriving after we had already queued a cancel still books the money', function () use ($deliver, $tx) {
    $inv = Sc::invoice('140.00');
    [$link] = Sc::liveLink($inv);
    MdBillingSuite\QuickPay\LinkService::queueCancel($link, 'test_race');
    $pid = Sc::$rzp->pay($link->rzp_link_id);          // customer paid before our cancel reached Razorpay
    eq('ok', $deliver(Sc::link($inv), $pid));
    eq(1, count($tx($pid)));
    eq('Paid', Sc::inv($inv)['status']);
    eq('paid', Sc::link($inv)->status);
});
t('missed webhook: cron recovery books the payment', function () use ($paidLink, $due, $tx) {
    [$inv, , $pid] = $paidLink('150.00');           // no webhook is ever delivered
    $due($inv);
    $stats = Cron::run();
    eq(1, count($tx($pid)));
    eq('Paid', Sc::inv($inv)['status']);
    eq('paid', Sc::link($inv)->status);
});
t('missed webhook when Razorpay does not list payments on the link: falls back to the order\'s payments', function () use ($paidLink, $due, $tx) {
    Sc::$rzp->inject['payments_hidden'] = true;
    [$inv, , $pid] = $paidLink('151.00');
    $due($inv);
    Sc::$rzp->routes = [];
    Cron::run();
    unset(Sc::$rzp->inject['payments_hidden']);
    ok(Sc::$rzp->n('order_payments') >= 1, 'used GET /orders/{id}/payments');
    eq(1, count($tx($pid)));
});
t('Razorpay unreachable while verifying: webhook answers 503 (so Razorpay retries), nothing booked, retry succeeds', function () use ($paidLink, $deliver, $tx) {
    [$inv, $link, $pid] = $paidLink('152.00');
    Sc::$rzp->failRoutes['fetch_payment'] = 1;
    eq('retry', $deliver($link, $pid));
    eq(0, count($tx($pid)));
    eq(null, Sc::ledger($pid), 'nothing is trusted or stored before verification');
    eq('ok', $deliver($link, $pid));
    eq(1, count($tx($pid)));
});

// Four real processes deliver the SAME webhook at the same instant.
Sc::fresh();
$state = tempnam(sys_get_temp_dir(), 'mdqp_state');
file_put_contents($state, '');
Sc::$rzp->stateFile = $state;
$concInv = Sc::invoice('333.00');
[$concLink] = Sc::liveLink($concInv);
$concPid = Sc::$rzp->pay($concLink->rzp_link_id);
$body = Sc::$rzp->webhookBody('payment_link.paid', $concLink->rzp_link_id, $concPid);
$bodyFile = $state . '.body';
file_put_contents($bodyFile, $body);
$sig = hash_hmac('sha256', $body, MdBillingSuite\QuickPay\Secrets::get('webhook_secret'));
$barrier = $state . '.go';
@unlink($barrier);
$procs = [];
for ($w = 0; $w < 4; $w++) {
    $p = proc_open([PHP_BINARY, '-c', (string) php_ini_loaded_file(), __DIR__ . '/worker_webhook.php', $state, $barrier, $bodyFile, $sig], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
    $procs[] = [$p, $pipes];
}
usleep(2500000);
file_put_contents($barrier, '1');
$wres = [];
foreach ($procs as [$p, $pipes]) {
    $o = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($p);
    if (preg_match('/RESULT:(\w+)/', $o, $m)) {
        $wres[] = $m[1];
    }
}
group('Concurrent duplicate webhook deliveries (4 real processes)');
t('all four deliveries were acknowledged', fn() => eq(['ok', 'ok', 'ok', 'ok'], $wres));
t('exactly ONE WHMCS transaction exists for the payment', fn() => eq(1, count($tx($concPid))));
t('exactly ONE ledger row; invoice Paid with the right amount', function () use ($concPid, $concInv, $tx) {
    eq(1, Capsule::table('mod_md_quickpay_payments')->where('rzp_payment_id', $concPid)->count());
    eq('Paid', Sc::inv($concInv)['status']);
    eq('333.00', $tx($concPid)[0]->amountin);
});
@unlink($state);
@unlink($bodyFile);
@unlink($barrier);
Sc::fresh();

// ---------------------------------------------------------------------------------------------
group('Webhook authenticity');
t('invalid signature -> 401, nothing happens, no Razorpay call', function () use ($paidLink, $tx) {
    [$inv, $link, $pid] = $paidLink('160.00');
    $before = Sc::apiCalls();
    $body = Sc::$rzp->webhookBody('payment_link.paid', $link->rzp_link_id, $pid);
    eq('invalid_signature', Sc::webhook($body, str_repeat('0', 64)));
    eq('invalid_signature', Sc::webhook($body, ''));
    eq('invalid_signature', Sc::webhook($body, 'garbage'));
    eq('invalid_signature', Sc::webhook($body, hash_hmac('sha256', $body, 'some-other-secret')));
    eq('invalid_signature', Sc::webhook($body . ' ', hash_hmac('sha256', $body, MdBillingSuite\QuickPay\Secrets::get('webhook_secret'))));
    eq($before, Sc::apiCalls());
    eq(0, count($tx($pid)));
    eq('Unpaid', Sc::inv($inv)['status']);
});
t('the OFFICIAL module\'s webhook secret is not accepted (separate secret)', function () use ($paidLink) {
    [, $link, $pid] = $paidLink('160.00');
    $body = Sc::$rzp->webhookBody('payment_link.paid', $link->rzp_link_id, $pid);
    eq('invalid_signature', Sc::webhook($body, hash_hmac('sha256', $body, 'razorpay-official-module-secret')));
});
t('valid signature but invalid JSON -> 400', function () {
    $b = 'not json {{{';
    eq('invalid_json', Sc::webhook($b));
});
t('non-POST -> 405; oversized body -> 413', function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    MdBillingSuite\QuickPay\WebhookEndpoint::handle('{}');
    $o = json_decode((string) ob_get_clean(), true);
    eq('method_not_allowed', $o['status']);
    $big = json_encode(['event' => 'x', 'pad' => str_repeat('A', 1048600)]);
    eq('too_large', Sc::webhook($big));
});
t('module inactive (deactivated) -> 503, never processes', function () use ($paidLink, $tx) {
    [, $link, $pid] = $paidLink('160.00');
    $rows = Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->get();
    Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->delete();
    Settings::flush();
    $r = Sc::event('payment_link.paid', $link->rzp_link_id, $pid);
    foreach ($rows as $row) {
        Capsule::table('tbladdonmodules')->insert(['module' => $row->module, 'setting' => $row->setting, 'value' => $row->value]);
    }
    Settings::flush();
    eq('inactive', $r);
    eq(0, count($tx($pid)));
});
t('events we do not subscribe to are ignored even for our own links', function () use ($paidLink, $tx) {
    [, $link, $pid] = $paidLink('160.00');
    $before = Sc::apiCalls();
    foreach (['order.paid', 'payment.captured', 'payment.failed', 'refund.created', ''] as $ev) {
        eq('ignored', Sc::event($ev, $link->rzp_link_id, $pid), $ev);
    }
    eq($before, Sc::apiCalls());
    eq(0, count($tx($pid)));
});
t('payment links NOT created by MD Quick Pay are ignored (unrelated merchant links)', function () use ($tx) {
    $before = Sc::apiCalls();
    $body = json_encode(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_UNRELATED123']], 'payment' => ['entity' => ['id' => 'pay_UNRELATED123']]]]);
    eq('ignored', Sc::webhook($body));
    eq($before, Sc::apiCalls());
    eq(0, count($tx('pay_UNRELATED123')));
    eq(null, Sc::ledger('pay_UNRELATED123'));
});
t('a malformed link id in the payload is ignored', function () {
    $body = json_encode(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => "plink_x'; DROP TABLE tblinvoices;--"]]]]);
    eq('ignored', Sc::webhook($body));
});
t('Razorpay gateway unavailable -> 503 so the event is redelivered', function () use ($paidLink) {
    [, $link, $pid] = $paidLink('160.00');
    Sc::$cfg->active = false;
    $r = Sc::event('payment_link.paid', $link->rzp_link_id, $pid);
    Sc::$cfg->active = true;
    eq('gateway_unavailable', $r);
});

// ---------------------------------------------------------------------------------------------
group('The webhook payload is never trusted: independent verification');
t('payment id from ANOTHER link named in the webhook is rejected (association check)', function () use ($deliver, $tx) {
    $invA = Sc::invoice('200.00');
    [$linkA] = Sc::liveLink($invA);
    $invB = Sc::invoice('200.00');
    [$linkB] = Sc::liveLink($invB);
    $payB = Sc::$rzp->pay($linkB->rzp_link_id);
    $deliver($linkA, $payB);            // forged: claims B's payment belongs to A
    eq(0, count($tx($payB)), 'not booked anywhere');
    eq('Unpaid', Sc::inv($invA)['status']);
    eq('Unpaid', Sc::inv($invB)['status'], 'B only gets paid via ITS own link');
    eq(null, Sc::ledger($payB));
    $deliver(Sc::link($invB), $payB);
    eq('Paid', Sc::inv($invB)['status']);
});
t('payload claiming "paid" for a link Razorpay says is unpaid books nothing', function () use ($tx) {
    $inv = Sc::invoice('210.00');
    [$link] = Sc::liveLink($inv);
    $fakeBody = json_encode(['event' => 'payment_link.paid', 'payload' => [
        'payment_link' => ['entity' => ['id' => $link->rzp_link_id, 'status' => 'paid']],
        'payment' => ['entity' => ['id' => 'pay_FORGED000001', 'amount' => 21000, 'status' => 'captured']]]]);
    Sc::webhook($fakeBody);
    eq(0, count($tx('pay_FORGED000001')));
    eq('Unpaid', Sc::inv($inv)['status']);
});
t('authorised-but-not-captured, failed and abandoned payments book nothing', function () use ($tx, $deliver) {
    foreach ([['status' => 'authorized', 'captured' => false], ['status' => 'failed', 'captured' => false]] as $opts) {
        $inv = Sc::invoice('220.00');
        [$link] = Sc::liveLink($inv);
        $pid = Sc::$rzp->pay($link->rzp_link_id, null, $opts);
        $deliver($link, $pid);
        eq(0, count($tx($pid)), $opts['status']);
        eq(null, Sc::ledger($pid), $opts['status'] . ' not ledgered');
        eq('Unpaid', Sc::inv($inv)['status']);
    }
    $inv = Sc::invoice('220.00');
    [$link] = Sc::liveLink($inv);                       // abandoned: customer never paid
    Sc::event('payment_link.expired', $link->rzp_link_id);
    eq('created', Sc::link($inv)->status);
    eq('Unpaid', Sc::inv($inv)['status']);
});
t('captured amount different from the link amount (unexpected partial payment) is preserved for review, not booked', function () use ($deliver, $tx, $activity) {
    $inv = Sc::invoice('500.00');
    [$link] = Sc::liveLink($inv);
    $p1 = Sc::$rzp->pay($link->rzp_link_id, 20000);
    eq('ok', Sc::event('payment_link.partially_paid', $link->rzp_link_id, $p1));
    eq(0, count($tx($p1)));
    eq('needs_review', Sc::ledger($p1)->state);
    eq(20000, (int) Sc::ledger($p1)->amount_paise, 'actual amount preserved');
    eq('partially_paid', Sc::link($inv)->status);
    $p2 = Sc::$rzp->pay($link->rzp_link_id, 30000);
    Sc::event('payment_link.paid', $link->rzp_link_id, $p2);
    eq('needs_review', Sc::ledger($p2)->state);
    eq('Unpaid', Sc::inv($inv)['status'], 'WHMCS untouched; an administrator reconciles');
    ok($activity($p1) >= 1, 'activity log entry for administrators');
});
t('captured currency other than INR -> review, not booked', function () use ($deliver, $tx) {
    $inv = Sc::invoice('230.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id, null, ['currency' => 'USD']);
    $deliver($link, $pid);
    eq(0, count($tx($pid)));
    eq('needs_review', Sc::ledger($pid)->state);
});

// ---------------------------------------------------------------------------------------------
group('Money is never silently discarded (payment vs the invoice at settlement time)');
t('invoice settled manually while the customer was paying: payment kept, flagged, NOT booked, no credit created', function () use ($deliver, $tx, $credit, $activity) {
    $inv = Sc::invoice('240.00');
    [$link] = Sc::liveLink($inv);
    localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => 'MDQP-ADMIN-' . $inv, 'gateway' => 'banktransfer', 'date' => date('Y-m-d H:i:s')]);
    $creditBefore = $credit();
    $pid = Sc::$rzp->pay($link->rzp_link_id);           // too late to stop it
    eq('ok', $deliver(Sc::link($inv), $pid));
    eq(0, count($tx($pid)), 'no duplicate settlement');
    $led = Sc::ledger($pid);
    eq('needs_review', $led->state);
    eq(24000, (int) $led->amount_paise, 'actual captured amount preserved');
    ok(strpos($led->review_reason, 'Paid') !== false, $led->review_reason);
    eq($creditBefore, $credit(), 'WHMCS did not turn the payment into silent client credit');
    ok($activity($pid) >= 1);
    eq('Paid', Sc::inv($inv)['status']);
});
t('invoice cancelled / refunded while paying: payment kept for review', function () use ($deliver, $tx) {
    foreach (['Cancelled', 'Refunded'] as $status) {
        $inv = Sc::invoice('241.00');
        [$link] = Sc::liveLink($inv);
        Capsule::table('tblinvoices')->where('id', $inv)->update(['status' => $status]);
        $pid = Sc::$rzp->pay($link->rzp_link_id);
        $deliver(Sc::link($inv), $pid);
        eq('needs_review', Sc::ledger($pid)->state, $status);
        eq(0, count($tx($pid)), $status);
    }
});
t('invoice reduced meanwhile (credit applied): the over-payment is preserved for review', function () use ($deliver, $tx) {
    $inv = Sc::invoice('300.00');
    [$link] = Sc::liveLink($inv);
    localAPI('AddCredit', ['clientid' => Sc::$clientId, 'description' => 'mdqp', 'amount' => '100.00']);
    localAPI('ApplyCredit', ['invoiceid' => $inv, 'amount' => '100.00']);
    $pid = Sc::$rzp->pay($link->rzp_link_id);           // customer paid the old 300.00
    $deliver(Sc::link($inv), $pid);
    eq('needs_review', Sc::ledger($pid)->state);
    ok(strpos(Sc::ledger($pid)->review_reason, 'overpayment') !== false);
    eq(0, count($tx($pid)));
    eq(20000, Sc::inv($inv)['balancePaise'], 'invoice balance untouched');
});
t('late fee added meanwhile: the captured (lower) amount is booked, the invoice stays Unpaid for the rest', function () use ($deliver, $tx) {
    $inv = Sc::invoice('500.00');
    [$link] = Sc::liveLink($inv);
    localAPI('UpdateInvoice', ['invoiceid' => $inv, 'newitemdescription' => ['Late fee'], 'newitemamount' => ['25.00'], 'newitemtaxed' => [0]]);
    $pid = Sc::$rzp->pay($link->rzp_link_id);           // paid the original 500.00
    $deliver(Sc::link($inv), $pid);
    eq('applied', Sc::ledger($pid)->state);
    eq('500.00', $tx($pid)[0]->amountin);
    $f = Sc::inv($inv);
    eq('Unpaid', $f['status']);
    eq(2500, $f['balancePaise']);
});
t('invoice moved to another client meanwhile: review', function () use ($deliver, $tx) {
    $inv = Sc::invoice('250.00');
    [$link] = Sc::liveLink($inv);
    $other = Fixtures::newClient('INR');
    Capsule::table('tblinvoices')->where('id', $inv)->update(['userid' => $other]);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    $deliver($link, $pid);
    eq('needs_review', Sc::ledger($pid)->state);
    eq(0, count($tx($pid)));
    Capsule::table('tblinvoices')->where('id', $inv)->update(['userid' => Sc::$clientId]);
    Fixtures::deleteClient($other);
});
t('invoice deleted meanwhile: review', function () use ($deliver, $tx) {
    $inv = Sc::invoice('250.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    Capsule::table('tblinvoices')->where('id', $inv)->delete();
    $deliver($link, $pid);
    eq('needs_review', Sc::ledger($pid)->state);
});

// ---------------------------------------------------------------------------------------------
group('Coexistence with the official Razorpay module (same payment id, same WHMCS ledger)');
t('official module booked the payment first: ours sees the identical transaction and does NOT book it again', function () use ($paidLink, $deliver, $tx) {
    [$inv, $link, $pid] = $paidLink('260.00');
    localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => $pid, 'gateway' => 'razorpay', 'amount' => '260.00', 'date' => date('Y-m-d H:i:s')]);
    eq('ok', $deliver(Sc::link($inv), $pid));
    eq(1, count($tx($pid)), 'still exactly one accounting entry');
    eq('applied_externally', Sc::ledger($pid)->state);
});
t('an existing transaction with the same id on a DIFFERENT invoice is not mistaken for ours -> review', function () use ($paidLink, $deliver, $tx) {
    [$inv, $link, $pid] = $paidLink('261.00');
    $other = Sc::invoice('261.00');
    localAPI('AddInvoicePayment', ['invoiceid' => $other, 'transid' => $pid, 'gateway' => 'razorpay', 'amount' => '261.00', 'date' => date('Y-m-d H:i:s')]);
    $deliver($link, $pid);
    eq(1, count($tx($pid)));
    eq('needs_review', Sc::ledger($pid)->state);
    eq('Unpaid', Sc::inv($inv)['status']);
});
t('an existing transaction with the same id but a different amount -> review', function () use ($paidLink, $deliver, $tx) {
    [$inv, $link, $pid] = $paidLink('262.00');
    localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => $pid, 'gateway' => 'razorpay', 'amount' => '100.00', 'date' => date('Y-m-d H:i:s')]);
    $deliver($link, $pid);
    eq(1, count($tx($pid)));
    eq('needs_review', Sc::ledger($pid)->state);
});
t('WHMCS\'s own duplicate guard (checkCbTransID, used by the official webhook) stops on a payment WE booked', function () use ($paidLink, $deliver) {
    [, $link, $pid] = $paidLink('263.00');
    $deliver($link, $pid);
    $p = proc_open([PHP_BINARY, '-c', (string) php_ini_loaded_file(), __DIR__ . '/worker_cbtrans.php', $pid], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
    $out = stream_get_contents($pipes[1]);
    proc_close($p);
    ok(strpos($out, 'CONTINUED') === false, 'official-module path is halted by WHMCS: ' . trim($out));
});
t('our payment links carry no whmcs_order_id note, so the official order.paid handler cannot match them', function () use ($paidLink) {
    [, $link] = $paidLink('264.00');
    $notes = Sc::$rzp->links[$link->rzp_link_id]['notes'];
    ok(!array_key_exists('whmcs_order_id', (array) $notes));
    eq(['md_qp', 'md_qp_invoice_id'], array_keys($notes));
});

// ---------------------------------------------------------------------------------------------
group('Interrupted reconciliation and recovery');
$ledgerRow = function (object $link, string $pid, bool $applyStarted) {
    return Capsule::table('mod_md_quickpay_payments')->insertGetId([
        'rzp_payment_id' => $pid, 'link_id' => $link->id, 'invoice_id' => $link->invoice_id, 'rzp_link_id' => $link->rzp_link_id,
        'amount_paise' => (int) $link->amount_paise, 'fee_paise' => 100, 'currency' => 'INR', 'env' => 'live',
        'captured_at' => date('Y-m-d H:i:s', Services::now() - 60), 'state' => 'processing',
        'apply_started_at' => $applyStarted ? date('Y-m-d H:i:s', Services::now() - 900) : null,
        'created_at' => date('Y-m-d H:i:s', Services::now() - 900), 'updated_at' => date('Y-m-d H:i:s', Services::now() - 900),
    ]);
};
t('crash AFTER AddInvoicePayment, BEFORE the ledger update: recovery finds the entry and does not book twice', function () use ($paidLink, $ledgerRow, $tx) {
    [$inv, $link, $pid] = $paidLink('270.00');
    $id = $ledgerRow($link, $pid, true);
    localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => $pid, 'gateway' => 'razorpay', 'amount' => '270.00', 'fees' => '1.00', 'date' => date('Y-m-d H:i:s')]);
    Cron::run();   // (the cancel pass may reconcile it first via the paid link; either way it is recovered once)
    eq(1, count($tx($pid)), 'no duplicate accounting entry');
    eq('applied', PaymentProcessor::get($id)->state, 'ours (we had started applying), not "external"');
    eq('Paid', Sc::inv($inv)['status']);
    Cron::run();
    eq(1, count($tx($pid)), 'a further run changes nothing');
});
t('crash BEFORE AddInvoicePayment: recovery books it exactly once', function () use ($paidLink, $ledgerRow, $tx) {
    [$inv, $link, $pid] = $paidLink('271.00');
    $id = $ledgerRow($link, $pid, false);
    Cron::run();
    Cron::run();
    eq(1, count($tx($pid)));
    eq('applied', PaymentProcessor::get($id)->state);
});
t('crash that left the entry but never marked the invoice Paid -> flagged, not silently "applied"', function () use ($paidLink, $ledgerRow) {
    [$inv, $link, $pid] = $paidLink('272.00');
    $id = $ledgerRow($link, $pid, true);
    // the accounting row exists, but WHMCS never ran its invoice-status update
    Capsule::table('tblaccounts')->insert(['userid' => Sc::$clientId, 'currency' => 0, 'gateway' => 'razorpay', 'date' => date('Y-m-d H:i:s'),
        'description' => 'half-applied', 'amountin' => '272.00', 'fees' => '0.00', 'amountout' => '0.00', 'rate' => '1.00000', 'transid' => $pid, 'invoiceid' => $inv, 'refundid' => 0]);
    $f = Sc::inv($inv);
    echo "       (GetInvoice after the half-applied crash: status {$f['status']}, balance {$f['balancePaise']} paise)\n";
    Cron::run();
    $state = PaymentProcessor::get($id)->state;
    ok($state === 'needs_review' || ($state === 'applied' && $f['status'] === 'Paid'), "state=$state");
});
t('the ledger-recovery pass leaves rows younger than 5 minutes alone (a live request may still own them)', function () use ($paidLink, $tx) {
    [$inv, $link, $pid] = $paidLink('273.00');
    $id = Capsule::table('mod_md_quickpay_payments')->insertGetId([
        'rzp_payment_id' => $pid, 'link_id' => $link->id, 'invoice_id' => $inv, 'rzp_link_id' => $link->rzp_link_id, 'amount_paise' => 27300,
        'currency' => 'INR', 'env' => 'live', 'state' => 'processing', 'updated_at' => date('Y-m-d H:i:s', Services::now()),
    ]);
    // keep the link out of the other cron passes so only the ledger-recovery pass could touch the row
    Capsule::table('mod_md_quickpay_links')->where('id', $link->id)->update(['status' => 'cancelled', 'active' => null, 'next_check_at' => null]);
    Cron::run();
    eq('processing', PaymentProcessor::get($id)->state);
    eq(0, count($tx($pid)));
    Sc::advance(301);
    Cron::run();                      // now old enough: recovered
    eq('applied', PaymentProcessor::get($id)->state);
    eq(1, count($tx($pid)));
});

// ---------------------------------------------------------------------------------------------
group('Test / live isolation (amendment C)');
t('TEST-mode payment is recorded in the ledger only: no WHMCS accounting, invoice untouched', function () {
    Sc::fresh(['env' => 'test', 'allowTest' => true]);
    $inv = Sc::invoice('310.00');
    [$link] = Sc::liveLink($inv);
    eq('test', $link->env);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    eq('ok', Sc::event('payment_link.paid', $link->rzp_link_id, $pid));
    eq('test_recorded', Sc::ledger($pid)->state);
    eq('test', Sc::ledger($pid)->env);
    eq(0, Capsule::table('tblaccounts')->where('transid', $pid)->count());
    eq('Unpaid', Sc::inv($inv)['status']);
});
t('TEST-mode payment settles the invoice ONLY with the explicit sandbox switch', function () {
    Sc::fresh(['env' => 'test', 'allowTest' => true, 'applyTest' => true]);
    $inv = Sc::invoice('311.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    Sc::event('payment_link.paid', $link->rzp_link_id, $pid);
    eq('applied', Sc::ledger($pid)->state);
    eq('Paid', Sc::inv($inv)['status']);
});
t('a TEST link whose payment arrives while LIVE keys are active is ignored (cannot settle production invoices)', function () {
    Sc::fresh(['env' => 'test', 'allowTest' => true, 'applyTest' => true]);
    $inv = Sc::invoice('312.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    Sc::$cfg->env = 'live';
    eq('ignored', Sc::event('payment_link.paid', $link->rzp_link_id, $pid));
    eq(0, Capsule::table('tblaccounts')->where('transid', $pid)->count());
    eq(null, Sc::ledger($pid));
    eq('Unpaid', Sc::inv($inv)['status']);
});
t('a LIVE link whose payment arrives while TEST keys are active is ignored too', function () {
    Sc::fresh(['env' => 'live']);
    $inv = Sc::invoice('313.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    Sc::$cfg->env = 'test';
    eq('ignored', Sc::event('payment_link.paid', $link->rzp_link_id, $pid));
    eq('Unpaid', Sc::inv($inv)['status']);
    Sc::$cfg->env = 'live';
});
t('a test-mode ledger row can never be settled later by a retry under live keys', function () {
    Sc::fresh(['env' => 'test', 'allowTest' => true]);
    $inv = Sc::invoice('314.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    Sc::event('payment_link.paid', $link->rzp_link_id, $pid);
    Sc::$cfg->env = 'live';
    Fixtures::setSetting('apply_test_payments', 'on');
    $id = Sc::ledger($pid)->id;
    eq('test_recorded', PaymentProcessor::reprocess((int) $id, true), 'final state is sticky');
    eq(0, Capsule::table('tblaccounts')->where('transid', $pid)->count());
});

Sc::fresh();
Fixtures::resetModuleData();
Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->whereNotIn('setting', ['version', 'access'])->delete();
Settings::flush();
finish();

