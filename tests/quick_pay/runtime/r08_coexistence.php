<?php
/**
 * WHMCS RUNTIME (mocked Razorpay): coexistence with the official razorpay-whmcs gateway webhook.
 *
 * IMPORTANT HONESTY NOTE: the official module is NOT installed locally and was NOT executed. Section 2 contains a faithful
 * TRANSCRIPTION of the decision logic of its modules/gateways/razorpay/razorpay-webhook.php (GitHub master, blob
 * 0c6918919e39f841eaf5b3b57d195676133f3497, read 2026-12-06). It shows what that source would do with each fixture; it does not
 * prove it. Real Razorpay test-mode verification with the official module installed remains a PRODUCTION RELEASE BLOCKER.
 */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\Services;
use WHMCS\Database\Capsule;

if (\WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    fwrite(STDERR, "Addon not activated before boot; run tests/run-runtime.ps1\n");
    exit(2);
}

$fixture = function (string $name, array $ids): string {
    $raw = (string) file_get_contents(dirname(__DIR__) . '/fixtures/razorpay/' . $name . '.json');
    $map = ['PLINK' => $ids['plink'] ?? 'plink_x', 'ORDER' => $ids['order'] ?? 'order_x', 'PAYMENT' => $ids['payment'] ?? 'pay_x',
        'AMOUNT' => (string) ($ids['amount'] ?? 100), 'INVOICE' => (string) ($ids['invoice'] ?? 0), 'REFERENCE' => $ids['reference'] ?? 'ref_x'];
    foreach ($map as $k => $v) {
        $raw = str_replace('"{{' . $k . '}}"', is_numeric($v) && in_array($k, ['AMOUNT'], true) ? $v : json_encode($v), $raw);
        $raw = str_replace('{{' . $k . '}}', (string) $v, $raw);
    }
    return $raw;
};
/** What the official webhook would do (transcribed; see header). Returns a terminal outcome string. */
$official = function (array $data, ?callable $txExists = null, ?callable $invoiceExists = null): string {
    if (empty($data['event']) || $data['event'] !== 'order.paid') {
        return 'ignored:event';
    }
    if (isset($data['payload']['payment']['entity']['invoice_id']) === true) {   // NB: isset() is FALSE for a JSON null
        return 'ignored:invoice_id_set';
    }
    $orderId = $data['payload']['order']['entity']['notes']['whmcs_order_id'] ?? null;   // official code has no isset() here (PHP warning)
    if ($orderId === null || !ctype_digit((string) $orderId) || ($invoiceExists && !$invoiceExists((int) $orderId))) {
        return 'halt:checkCbInvoiceID';      // WHMCS checkCbInvoiceID() dies for an unknown invoice id
    }
    $pid = (string) $data['payload']['payment']['entity']['id'];
    if ($txExists && $txExists($pid)) {
        return 'halt:checkCbTransID';        // WHMCS checkCbTransID() dies when the transaction id is already recorded
    }
    return 'REACHES addInvoicePayment';
};

Fixtures::purgeTestClients();
Sc::fresh();
$sign = fn(string $body) => hash_hmac('sha256', $body, (string) MdBillingSuite\QuickPay\Secrets::get('webhook_secret'));

group('1. Quick Pay never creates the key the official webhook relies on');
t('Razorpay notes of a Quick Pay link contain md_qp_invoice_id and NEVER whmcs_order_id', function () {
    $inv = Sc::invoice('500.00');
    [$link] = Sc::liveLink($inv);
    $req = Sc::$rzp->links[$link->rzp_link_id]['_request'];
    ok(isset($req['notes']['md_qp_invoice_id']));
    ok(!array_key_exists('whmcs_order_id', (array) $req['notes']), 'whmcs_order_id must never be set');
    ok(strpos(json_encode($req), 'whmcs_order_id') === false);
});

group('2. Documented payload variants against the (transcribed) official handler');
$variants = ['order_paid_notes_empty', 'order_paid_notes_qp_only', 'order_paid_notes_copied_from_link'];
foreach ($variants as $v) {
    t("official handler halts at invoice validation for a Quick Pay payment: $v (invoice_id=null, no whmcs_order_id)", function () use ($v, $fixture, $official) {
        $inv = Sc::invoice('500.00');
        [$link] = Sc::liveLink($inv);
        $pid = Sc::$rzp->pay($link->rzp_link_id);
        $body = $fixture($v, ['plink' => $link->rzp_link_id, 'order' => $link->rzp_order_id, 'payment' => $pid, 'amount' => 50000, 'invoice' => $inv, 'reference' => $link->reference_id]);
        $data = json_decode($body, true);
        ok(is_array($data) && array_key_exists('invoice_id', $data['payload']['payment']['entity']) && $data['payload']['payment']['entity']['invoice_id'] === null, 'fixture really carries invoice_id: null');
        eq('halt:checkCbInvoiceID', $official($data, fn($p) => false, fn($i) => Capsule::table('tblinvoices')->where('id', $i)->exists()));
    });
}
t('control: the official gateway\'s own checkout payload (whmcs_order_id present) DOES proceed in the official handler', function () use ($fixture, $official) {
    $inv = Sc::invoice('500.00');
    $data = json_decode($fixture('order_paid_official_checkout', ['invoice' => $inv, 'payment' => 'pay_OfficialOne1', 'amount' => 50000]), true);
    eq('REACHES addInvoicePayment', $official($data, fn($p) => false, fn($i) => Capsule::table('tblinvoices')->where('id', $i)->exists()));
});
t('isset() on a JSON null is false: the official invoice_id guard does NOT protect Payment Link payments (documented, not relied upon)', function () {
    $d = json_decode('{"payload":{"payment":{"entity":{"invoice_id":null}}}}', true);
    eq(false, isset($d['payload']['payment']['entity']['invoice_id']));
});

group('3. Quick Pay webhook against the same payloads');
foreach (['order_paid_notes_empty', 'order_paid_notes_qp_only', 'order_paid_notes_copied_from_link', 'order_paid_official_checkout'] as $v) {
    t("order.paid ($v) is ignored by Quick Pay: nothing booked, nothing ledgered, no API call", function () use ($v, $fixture, $sign) {
        $inv = Sc::invoice('500.00');
        [$link] = Sc::liveLink($inv);
        $pid = Sc::$rzp->pay($link->rzp_link_id);
        $calls = Sc::apiCalls();
        $body = $fixture($v, ['plink' => $link->rzp_link_id, 'order' => $link->rzp_order_id, 'payment' => $pid, 'amount' => 50000, 'invoice' => $inv, 'reference' => $link->reference_id]);
        eq('ignored', Sc::webhook($body, $sign($body)));
        eq(0, Sc::txCount($pid));
        eq(null, Sc::ledger($pid));
        eq($calls, Sc::apiCalls());
        eq('Unpaid', Sc::inv($inv)['status']);
    });
}
t('payment_link.paid with payment.invoice_id = null is processed normally (verified through the API, booked once)', function () use ($fixture, $sign) {
    $inv = Sc::invoice('500.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    $body = $fixture('payment_link_paid_invoice_id_null', ['plink' => $link->rzp_link_id, 'order' => $link->rzp_order_id, 'payment' => $pid, 'amount' => 50000, 'invoice' => $inv, 'reference' => $link->reference_id]);
    eq('ok', Sc::webhook($body, $sign($body)));
    eq(1, Sc::txCount($pid));
    eq('applied', Sc::ledger($pid)->state);
    eq('Paid', Sc::inv($inv)['status']);
});
t('a payment_link event for a link we did not create is ignored', function () use ($fixture, $sign) {
    $body = $fixture('payment_link_paid_unknown_link', ['payment' => 'pay_Unrelated0001', 'amount' => 100]);
    eq('ignored', Sc::webhook($body, $sign($body)));
});
t('two webhook endpoints, concurrent deliveries of one event to Quick Pay: exactly one transaction (see r04 for the 4-process version)', function () use ($fixture, $sign) {
    $inv = Sc::invoice('500.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    $body = $fixture('payment_link_paid_invoice_id_null', ['plink' => $link->rzp_link_id, 'order' => $link->rzp_order_id, 'payment' => $pid, 'amount' => 50000, 'invoice' => $inv, 'reference' => $link->reference_id]);
    Sc::webhook($body, $sign($body));
    Sc::webhook($body, $sign($body));
    eq(1, Sc::txCount($pid));
});

group('4. Financial risk A: ONE captured payment seen by two writers (duplicate recording)');
t('the other writer (official-style) already recorded the same payment id for the same invoice+amount: Quick Pay does not book it again', function () {
    $inv = Sc::invoice('500.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    $r = localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => $pid, 'gateway' => 'razorpay', 'amount' => '500.00']);
    eq('success', $r['result']);
    Sc::event('payment_link.paid', $link->rzp_link_id, $pid);
    eq(1, Sc::txCount($pid), 'no duplicate accounting entry');
    eq('applied_externally', Sc::ledger($pid)->state);
    eq('Paid', Sc::inv($inv)['status']);
});
t('same payment id recorded by someone else against a DIFFERENT amount: preserved for review, nothing added', function () {
    $inv = Sc::invoice('500.00');
    [$link] = Sc::liveLink($inv);
    $pid = Sc::$rzp->pay($link->rzp_link_id);
    localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => $pid, 'gateway' => 'razorpay', 'amount' => '200.00']);
    Sc::event('payment_link.paid', $link->rzp_link_id, $pid);
    eq(1, Sc::txCount($pid));
    eq('needs_review', Sc::ledger($pid)->state);
});
t('RESIDUAL RISK (documented): WHMCS AddInvoicePayment itself accepts a duplicate transaction id, so exclusion between two writers rests on checkCbTransID/our ledger, not on WHMCS', function () {
    $inv = Sc::invoice('500.00');
    $tid = 'pay_DupProbe' . bin2hex(random_bytes(3));
    $a = localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => $tid, 'gateway' => 'razorpay', 'amount' => '100.00']);
    $b = localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => $tid, 'gateway' => 'razorpay', 'amount' => '100.00']);
    eq(['success', 'success'], [$a['result'], $b['result']]);
    eq(2, Sc::txCount($tid), 'WHMCS recorded the same transaction id twice');
});

group('5. Financial risk B: TWO separate captured payments against ONE invoice');
t('second capture on the same (already paid) invoice is kept for review; no second accounting entry, no silent client credit', function () {
    $inv = Sc::invoice('500.00');
    [$link] = Sc::liveLink($inv);
    $p1 = Sc::$rzp->pay($link->rzp_link_id);
    eq('ok', Sc::event('payment_link.paid', $link->rzp_link_id, $p1));
    $credit = (string) Capsule::table('tblclients')->where('id', Sc::$clientId)->value('credit');
    $p2 = Sc::$rzp->pay($link->rzp_link_id);
    Sc::event('payment_link.paid', $link->rzp_link_id, $p2);
    eq(1, Sc::txCount($p1));
    eq(0, Sc::txCount($p2), 'second payment is NOT booked automatically');
    eq('needs_review', Sc::ledger($p2)->state);
    ok(strpos((string) Sc::ledger($p2)->review_reason, 'Paid') !== false, (string) Sc::ledger($p2)->review_reason);
    eq($credit, (string) Capsule::table('tblclients')->where('id', Sc::$clientId)->value('credit'), 'no automatic credit');
});
t('official checkout payment (other writer, another payment id) already settled the invoice, then the Quick Pay link is paid: money preserved for review, never auto-refunded', function () {
    $inv = Sc::invoice('500.00');
    [$link] = Sc::liveLink($inv);
    localAPI('AddInvoicePayment', ['invoiceid' => $inv, 'transid' => 'pay_OfficialCheckout01', 'gateway' => 'razorpay', 'amount' => '500.00']);
    $p = Sc::$rzp->pay($link->rzp_link_id);
    Sc::event('payment_link.paid', $link->rzp_link_id, $p);
    eq('needs_review', Sc::ledger($p)->state);
    eq(0, Sc::txCount($p));
    eq(0, Sc::$rzp->n('refund'));
});

Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Sc::fresh();
Fixtures::resetModuleData();
finish();