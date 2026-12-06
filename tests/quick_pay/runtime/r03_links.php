<?php
/** WHMCS RUNTIME (mocked Razorpay): payment-link lifecycle, cancellation, ambiguity, hooks, cron, concurrency. */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\Cron;
use MdBillingSuite\QuickPay\LinkService;
use MdBillingSuite\QuickPay\Services;
use MdBillingSuite\QuickPay\Settings;
use WHMCS\Database\Capsule;

if (\WHMCS\Config\Setting::getValue('AddonModulesHooks') !== 'mdbillingsuite_whmcs') {
    fwrite(STDERR, "Addon not activated before boot; run tests/run-runtime.ps1\n");
    exit(2);
}

// information_schema statistics are cached by MySQL 8, so learn the next id by consuming one.
$nextLinkId = function () {
    $id = (int) Capsule::table('mod_md_quickpay_links')->insertGetId(['invoice_id' => 1, 'client_id' => 1, 'amount_paise' => 1,
        'currency' => 'INR', 'env' => 'live', 'status' => 'failed', 'active' => null, 'reference_id' => 'probe_' . bin2hex(random_bytes(4))]);
    Capsule::table('mod_md_quickpay_links')->where('id', $id)->delete();
    return $id + 1;
};
$reduceBy = function (int $invoice, string $amount) {
    localAPI('AddCredit', ['clientid' => Sc::$clientId, 'description' => 'mdqp test', 'amount' => $amount]);
    return localAPI('ApplyCredit', ['invoiceid' => $invoice, 'amount' => $amount]);
};
$addFee = fn(int $invoice, string $amount) => localAPI('UpdateInvoice', ['invoiceid' => $invoice, 'newitemdescription' => ['Late fee'], 'newitemamount' => [$amount], 'newitemtaxed' => [0]]);
$due = fn(int $invoice) => Capsule::table('mod_md_quickpay_links')->where('invoice_id', $invoice)->where('active', 1)->update(['next_check_at' => date('Y-m-d H:i:s', Services::now() - 5)]);
$live = fn(int $invoice) => Capsule::table('mod_md_quickpay_links')->where('invoice_id', $invoice)->where('active', 1)->count();

// ---------------------------------------------------------------------------------------------
group('Create and reuse');
Sc::fresh();
$inv = Sc::invoice('500.00');
$first = null;
t('first click creates exactly one Razorpay link and returns its rzp.io URL', function () use ($inv, &$first) {
    $r = Sc::start($inv);
    eq('redirect', $r['code'], json_encode($r));
    ok(strpos($r['url'], 'https://rzp.io/') === 0, $r['url']);
    $first = $r['url'];
    eq(1, Sc::$rzp->n('create'));
    $row = Sc::link($inv);
    eq('created', $row->status);
    eq(1, (int) $row->active);
    eq(50000, (int) $row->amount_paise);
    eq('INR', $row->currency);
    eq('live', $row->env);
    ok(preg_match('/^mdqpl_[0-9a-f]{6}_\d+$/', $row->reference_id) === 1, $row->reference_id);
    ok(strlen($row->reference_id) <= 40);
    ok(preg_match('/^plink_/', $row->rzp_link_id) === 1);
    ok(preg_match('/^order_/', (string) $row->rzp_order_id) === 1);
    eq($first, $row->short_url);
    ok(abs((int) $row->expire_by - (Services::now() + 30 * 86400)) < 5, '30 day default expiry');
});
t('the Razorpay request matches the PRD exactly (and sends no customer data)', function () use ($inv) {
    $row = Sc::link($inv);
    $rq = Sc::$rzp->links[$row->rzp_link_id]['_request'];
    eq(50000, $rq['amount']);
    eq('INR', $rq['currency']);
    eq(false, $rq['accept_partial']);
    eq($row->reference_id, $rq['reference_id']);
    eq('Invoice #' . $inv, $rq['description']);
    eq(['sms' => false, 'email' => false], $rq['notify']);
    eq(false, $rq['reminder_enable']);
    eq(['md_qp' => '1', 'md_qp_invoice_id' => (string) $inv], $rq['notes']);
    ok(!isset($rq['customer']) && !isset($rq['callback_url']));
    ok(strpos(json_encode($rq), 'whmcs_order_id') === false);
});
t('repeated clicks reuse the link: one create, same URL, verified against Razorpay each time', function () use ($inv, &$first) {
    for ($i = 0; $i < 4; $i++) {
        $r = Sc::start($inv);
        eq('redirect', $r['code']);
        eq($first, $r['url']);
    }
    eq(1, Sc::$rzp->n('create'));
    eq(4, Sc::$rzp->n('fetch_link'), 'never redirects to a link it has not just verified');
    eq(1, count(Sc::links($inv)));
});
t('a custom expiry setting is honoured (7 days)', function () {
    Fixtures::setSetting('expiry_days', '7');
    $i = Sc::invoice('10.00');
    Sc::start($i);
    ok(abs((int) Sc::link($i)->expire_by - (Services::now() + 7 * 86400)) < 5);
    Fixtures::setSetting('expiry_days', '30');
});

// ---------------------------------------------------------------------------------------------
group('Amount changes: cancel the old link BEFORE issuing a replacement');
t('credit applied (balance decreases) -> old link cancelled first, new link for the new balance', function () use ($reduceBy) {
    $i = Sc::invoice('500.00');
    [$l1, $u1] = Sc::liveLink($i);
    $reduceBy($i, '100.00');
    eq(40000, Sc::inv($i)['balancePaise']);
    Sc::$rzp->routes = [];
    $r = Sc::start($i);
    eq('redirect', $r['code']);
    ok($r['url'] !== $u1);
    $rows = Sc::links($i);
    eq(2, count($rows));
    eq('cancelled', $rows[0]->status);
    eq(null, $rows[0]->active);
    eq('created', $rows[1]->status);
    eq(40000, (int) $rows[1]->amount_paise);
    eq('cancelled', Sc::$rzp->links[$l1->rzp_link_id]['status'], 'old link is dead at Razorpay');
    $seq = Sc::$rzp->routes;
    ok(array_search('cancel', $seq) < array_search('create', $seq), 'cancel precedes create: ' . implode(',', $seq));
});
t('late fee added (balance increases) -> replacement for the higher balance', function () use ($addFee) {
    $i = Sc::invoice('500.00');
    Sc::liveLink($i);
    $addFee($i, '25.00');
    $r = Sc::start($i);
    eq('redirect', $r['code']);
    eq(52500, (int) Sc::link($i)->amount_paise);
    eq(1, Capsule::table('mod_md_quickpay_links')->where('invoice_id', $i)->where('active', 1)->count());
});
t('partial payment recorded by an administrator -> link re-issued for the remaining balance', function () {
    $i = Sc::invoice('500.00');
    Sc::liveLink($i);
    localAPI('AddInvoicePayment', ['invoiceid' => $i, 'transid' => 'MDQP-ADMIN-' . $i, 'gateway' => 'banktransfer', 'date' => date('Y-m-d H:i:s'), 'amount' => '200.00']);
    $r = Sc::start($i);
    eq('redirect', $r['code']);
    eq(30000, (int) Sc::link($i)->amount_paise);
});
t('if the old link cannot be confirmed cancelled, NO second payable link is created', function () use ($reduceBy, $live) {
    $i = Sc::invoice('500.00');
    [$l1] = Sc::liveLink($i);
    $reduceBy($i, '50.00');
    Sc::$rzp->failRoutes['cancel'] = 1;
    $creates = Sc::$rzp->n('create');
    $r = Sc::start($i);
    eq('busy', $r['code']);
    eq($creates, Sc::$rzp->n('create'), 'no replacement was issued');
    eq('cancel_pending', Sc::link($i)->status);
    eq('created', Sc::$rzp->links[$l1->rzp_link_id]['status'], 'old link still exists remotely - and we still track it');
    eq(1, $live($i));
    // network recovers: the next click finishes the cancel and issues the replacement
    $r = Sc::start($i);
    eq('redirect', $r['code']);
    eq('cancelled', Sc::$rzp->links[$l1->rzp_link_id]['status']);
    eq(1, $live($i));
});
t('remote expiry is detected: no cancel call needed, a fresh link is issued', function () {
    $i = Sc::invoice('120.00');
    [$l1, $u1] = Sc::liveLink($i);
    Sc::$rzp->expire($l1->rzp_link_id);
    $cancels = Sc::$rzp->n('cancel');
    $r = Sc::start($i);
    eq('redirect', $r['code']);
    ok($r['url'] !== $u1);
    eq($cancels, Sc::$rzp->n('cancel'));
    eq('expired', Sc::links($i)[0]->status);
});
t('link cancelled in the Razorpay dashboard is detected and replaced', function () {
    $i = Sc::invoice('120.00');
    [$l1, $u1] = Sc::liveLink($i);
    Sc::$rzp->links[$l1->rzp_link_id]['status'] = 'cancelled';
    $r = Sc::start($i);
    eq('redirect', $r['code']);
    ok($r['url'] !== $u1);
    eq('cancelled', Sc::links($i)[0]->status);
});
t('a link close to expiry (<1h left) is not reused', function () {
    $i = Sc::invoice('120.00');
    [$l1, $u1] = Sc::liveLink($i);
    Sc::advance(30 * 86400 - 1800);
    $r = Sc::start($i);
    eq('redirect', $r['code']);
    ok($r['url'] !== $u1);
    ok((int) Sc::link($i)->expire_by - Services::now() > 29 * 86400);
});

// ---------------------------------------------------------------------------------------------
group('Eligibility is enforced at click time');
t('module disabled -> no Razorpay call at all', function () {
    $i = Sc::invoice('50.00');
    Fixtures::setSetting('enabled', '');
    $before = Sc::apiCalls();
    eq('disabled', Sc::start($i)['code']);
    eq($before, Sc::apiCalls());
    Fixtures::setSetting('enabled', 'on');
});
t('official Razorpay gateway unavailable -> fails gracefully', function () {
    $i = Sc::invoice('50.00');
    Sc::$cfg->active = false;
    $before = Sc::apiCalls();
    eq('unavailable', Sc::start($i)['code']);
    eq($before, Sc::apiCalls());
    Sc::$cfg->active = true;
});
t('TEST keys refused by default; allowed only when explicitly enabled', function () {
    $i = Sc::invoice('50.00');
    Sc::$cfg->env = 'test';
    eq('unavailable', Sc::start($i)['code']);
    Fixtures::setSetting('allow_test_keys', 'on');
    eq('redirect', Sc::start($i)['code']);
    eq('test', Sc::link($i)->env);
    ok(preg_match('/^mdqpt_/', Sc::link($i)->reference_id) === 1, 'test references are distinguishable');
    Fixtures::setSetting('allow_test_keys', '');
    Sc::$cfg->env = 'live';
});
t('a TEST-mode link is never reused once live keys are active (and is cancelled, not trusted)', function () {
    $i = Sc::invoice('50.00');
    Sc::$cfg->env = 'test';
    Fixtures::setSetting('allow_test_keys', 'on');
    [$l, $u] = Sc::liveLink($i);
    Sc::$cfg->env = 'live';
    Fixtures::setSetting('allow_test_keys', '');
    $r = Sc::start($i);
    ok($r['code'] === 'busy' || $r['code'] === 'redirect');
    if ($r['code'] === 'redirect') {
        ok($r['url'] !== $u);
        eq('live', Sc::link($i)->env);
    }
});
t('paid / cancelled / other-gateway / non-INR invoices never reach Razorpay', function () {
    $paid = Sc::invoice('5.00');
    localAPI('AddInvoicePayment', ['invoiceid' => $paid, 'transid' => 'MDQP-P-' . $paid, 'gateway' => 'banktransfer', 'date' => date('Y-m-d H:i:s')]);
    $canc = Sc::invoice('5.00');
    localAPI('UpdateInvoice', ['invoiceid' => $canc, 'status' => 'Cancelled']);
    $bank = Sc::invoice('5.00', 'banktransfer');
    $usdClient = Fixtures::newClient('USD');
    $usd = Fixtures::newInvoice($usdClient, '5.00', 'razorpay');
    $before = Sc::apiCalls();
    eq('paid', Sc::start($paid)['code']);
    eq('not_payable', Sc::start($canc)['code']);
    eq('wrong_gateway', Sc::start($bank)['code']);
    eq('currency', Sc::start($usd, $usdClient)['code']);
    eq('not_found', Sc::start(987654321)['code']);
    eq($before, Sc::apiCalls());
    Fixtures::deleteClient($usdClient);
});
t('a token for another client is refused', function () {
    $i = Sc::invoice('50.00');
    eq('not_found', Sc::start($i, Sc::$clientId + 999)['code']);
});

// ---------------------------------------------------------------------------------------------
group('Razorpay API errors and bad responses');
t('rejected create (HTTP 400) -> graceful, no live link left behind, recovers afterwards', function () use ($live) {
    $i = Sc::invoice('50.00');
    Sc::$rzp->statusRoutes['create'] = [400, 'amount: invalid'];
    eq('unavailable', Sc::start($i)['code']);
    eq('failed', Sc::link($i)->status);
    eq(0, $live($i));
    unset(Sc::$rzp->statusRoutes['create']);
    eq('redirect', Sc::start($i)['code']);
});
t('rejected credentials (HTTP 401) -> graceful', function () use ($live) {
    $i = Sc::invoice('50.00');
    Sc::$rzp->statusRoutes['create'] = [401, 'The api key provided is invalid'];
    eq('unavailable', Sc::start($i)['code']);
    eq(0, $live($i));
    unset(Sc::$rzp->statusRoutes['create']);
});
t('a response with a non-Razorpay URL is never redirected to; the link is queued for cancellation', function () {
    $i = Sc::invoice('50.00');
    Sc::$rzp->inject['POST /payment_links'] = 'bad_url';
    eq('unavailable', Sc::start($i)['code']);
    unset(Sc::$rzp->inject['POST /payment_links']);
    $row = Sc::link($i);
    eq('cancel_pending', $row->status);
    eq('invalid_response', $row->cancel_reason);
    ok($row->rzp_link_id !== null, 'id kept so the stray link can be cancelled');
    Cron::run();
    eq('cancelled', Sc::$rzp->links[$row->rzp_link_id]['status']);
});
t('a response with a different amount is rejected the same way', function () {
    $i = Sc::invoice('50.00');
    Sc::$rzp->inject['POST /payment_links'] = 'wrong_amount';
    eq('unavailable', Sc::start($i)['code']);
    unset(Sc::$rzp->inject['POST /payment_links']);
    eq('cancel_pending', Sc::link($i)->status);
});

// ---------------------------------------------------------------------------------------------
group('Ambiguous creation: never blindly retried');
t('timeout AFTER Razorpay created the link: found by reference, adopted, exactly one link exists', function () {
    $i = Sc::invoice('77.00');
    $links = count(Sc::$rzp->links);
    Sc::$rzp->inject['POST /payment_links'] = 'timeout_after_create';
    $creates = Sc::$rzp->n('create');
    $r = Sc::start($i);
    unset(Sc::$rzp->inject['POST /payment_links']);
    eq('redirect', $r['code'], json_encode($r));
    eq($creates + 1, Sc::$rzp->n('create'), 'single create call');
    eq($links + 1, count(Sc::$rzp->links), 'single remote link');
    eq(1, Sc::$rzp->n('find'));
    eq('created', Sc::link($i)->status);
    eq(Sc::link($i)->short_url, $r['url']);
});
t('timeout BEFORE creation: customer asked to retry, still only one create, no second payable link', function () use ($live) {
    $i = Sc::invoice('78.00');
    Sc::$rzp->inject['POST /payment_links'] = 'timeout_before_create';
    $c0 = Sc::$rzp->n('create');
    eq('busy', Sc::start($i)['code']);
    eq('uncertain', Sc::link($i)->status);
    unset(Sc::$rzp->inject['POST /payment_links']);
    eq('busy', Sc::start($i)['code'], 'a young uncertain create is not re-created');
    eq($c0 + 1, Sc::$rzp->n('create'), 'the create was NOT retried');
    eq(1, $live($i));
    // after 10 minutes the row is closed (watched for orphans) and a fresh reference is used
    Sc::advance(601);
    $r = Sc::start($i);
    eq('redirect', $r['code']);
    $rows = Sc::links($i);
    eq('failed', $rows[0]->status);
    eq('orphan_watch', $rows[0]->recon_status);
    ok($rows[0]->reference_id !== $rows[1]->reference_id, 'new reference for the new attempt');
    eq($c0 + 2, Sc::$rzp->n('create'));
});
t('an orphan that appears at Razorpay later is found by cron, adopted and cancelled', function () {
    $i = Sc::invoice('79.00');
    Sc::$rzp->inject['POST /payment_links'] = 'timeout_before_create';
    Sc::start($i);
    unset(Sc::$rzp->inject['POST /payment_links']);
    Sc::advance(601);
    Sc::start($i);                                    // closes the first row as orphan_watch
    $orphan = Sc::links($i)[0];
    // ...and the "lost" create shows up at Razorpay after all:
    $rid = 'plink_ORPHAN' . random_int(100000, 999999);
    Sc::$rzp->links[$rid] = ['id' => $rid, 'amount' => (int) $orphan->amount_paise, 'amount_paid' => 0, 'currency' => 'INR', 'reference_id' => $orphan->reference_id,
        'status' => 'created', 'short_url' => 'https://rzp.io/rzp/orphanX', 'order_id' => 'order_ORPHAN1', 'expire_by' => Services::now() + 86400, 'notes' => [], '_request' => []];
    Sc::advance(3700);
    for ($run = 0; $run < 6 && Sc::$rzp->links[$rid]['status'] !== 'cancelled'; $run++) {
        Cron::run();                                   // run 1 finds + adopts (queues the cancel), a later run cancels it
    }
    ok($run <= 3, "cancelled within a few cron runs (took $run)");
    eq('cancelled', Sc::$rzp->links[$rid]['status'], 'stray orphan link was cancelled');
    $row = Capsule::table('mod_md_quickpay_links')->where('id', $orphan->id)->first();
    eq($rid, $row->rzp_link_id);
    eq('cancelled', $row->status);
});
t('Razorpay answering "reference already used" is resolved by lookup, not by creating again', function () use ($nextLinkId) {
    $i = Sc::invoice('80.00');
    $ref = LinkService::reference($nextLinkId(), 'live');
    $rid = 'plink_PRESEED' . random_int(100000, 999999);
    Sc::$rzp->links[$rid] = ['id' => $rid, 'amount' => 8000, 'amount_paid' => 0, 'currency' => 'INR', 'reference_id' => $ref, 'status' => 'created',
        'short_url' => 'https://rzp.io/rzp/preseed', 'order_id' => 'order_PRESEED1', 'expire_by' => Services::now() + 86400 * 30, 'notes' => [], '_request' => []];
    $r = Sc::start($i);
    eq('redirect', $r['code'], json_encode($r));
    eq('https://rzp.io/rzp/preseed', $r['url']);
    eq($rid, Sc::link($i)->rzp_link_id);
});

// ---------------------------------------------------------------------------------------------
group('Invoice hooks queue cancellation (database only, no API calls inside hooks)');
t('UpdateInvoiceTotal: a changed balance queues the link for cancellation without calling Razorpay', function () use ($addFee) {
    $i = Sc::invoice('500.00');
    [$l] = Sc::liveLink($i);
    $before = Sc::apiCalls();
    $addFee($i, '10.00');
    eq($before, Sc::apiCalls(), 'hook made no API call');
    $row = Sc::link($i);
    eq('cancel_pending', $row->status);
    eq('amount_changed', $row->cancel_reason);
    eq('created', Sc::$rzp->links[$l->rzp_link_id]['status'], 'still payable remotely until cron cancels it');
    Cron::run();
    eq('cancelled', Sc::$rzp->links[$l->rzp_link_id]['status']);
    eq('cancelled', Sc::link($i)->status);
});
t('a payment by someone else (AddInvoicePayment hook) queues cancellation of the stale link', function () {
    $i = Sc::invoice('500.00');
    Sc::liveLink($i);
    $before = Sc::apiCalls();
    localAPI('AddInvoicePayment', ['invoiceid' => $i, 'transid' => 'MDQP-X-' . $i, 'gateway' => 'banktransfer', 'date' => date('Y-m-d H:i:s'), 'amount' => '100.00']);
    eq($before, Sc::apiCalls());
    eq('cancel_pending', Sc::link($i)->status);
});
t('invoice paid in full by another route (InvoicePaid hook) queues cancellation; cron cancels it', function () {
    $i = Sc::invoice('500.00');
    [$l] = Sc::liveLink($i);
    localAPI('AddInvoicePayment', ['invoiceid' => $i, 'transid' => 'MDQP-FULL-' . $i, 'gateway' => 'banktransfer', 'date' => date('Y-m-d H:i:s')]);
    eq('Paid', Sc::inv($i)['status']);
    eq('cancel_pending', Sc::link($i)->status);
    Cron::run();
    eq('cancelled', Sc::$rzp->links[$l->rzp_link_id]['status']);
});
t('invoice cancelled: queued by hook or, failing that, by the cron consistency check', function () use ($due) {
    $i = Sc::invoice('500.00');
    [$l] = Sc::liveLink($i);
    localAPI('UpdateInvoice', ['invoiceid' => $i, 'status' => 'Cancelled']);
    $queued = Sc::link($i)->status === 'cancel_pending';
    echo '       (InvoiceCancelled hook fired through UpdateInvoice: ', $queued ? 'yes' : 'no - covered by cron check', ")\n";
    $due($i);
    Cron::run();
    eq('cancelled', Sc::$rzp->links[$l->rzp_link_id]['status']);
});
t('gateway switched away from Razorpay on the invoice: link cancelled', function () use ($due) {
    $i = Sc::invoice('500.00');
    [$l] = Sc::liveLink($i);
    Capsule::table('tblinvoices')->where('id', $i)->update(['paymentmethod' => 'banktransfer']); // bypasses every hook
    $due($i);
    Cron::run();
    eq('cancelled', Sc::$rzp->links[$l->rzp_link_id]['status'], 'cron consistency check is the safety net for missed hooks');
});
t('hooks never throw into WHMCS even when the module is broken', function () use ($addFee) {
    $i = Sc::invoice('500.00');
    Sc::liveLink($i);
    $broken = new class implements MdBillingSuite\QuickPay\GatewayConfig {
        public function moduleName(): string { throw new RuntimeException('boom'); }
        public function credentials(): ?MdBillingSuite\QuickPay\Credentials { throw new RuntimeException('boom'); }
        public function unavailableReason(): string { return ''; }
    };
    Services::override('gatewayConfig', $broken);
    $r = $addFee($i, '1.00');
    Services::override('gatewayConfig', Sc::$cfg);
    eq('success', $r['result'], 'WHMCS operation unaffected');
});

// ---------------------------------------------------------------------------------------------
group('Cron: bounded, indexed, backed off');
t('terminal links are never fetched again (no historic scans)', function () {
    Fixtures::resetModuleData();
    for ($n = 0; $n < 25; $n++) {
        Capsule::table('mod_md_quickpay_links')->insert(['invoice_id' => 8000 + $n, 'client_id' => 1, 'amount_paise' => 100, 'currency' => 'INR', 'env' => 'live',
            'status' => ['paid', 'cancelled', 'expired', 'failed'][$n % 4], 'active' => null, 'reference_id' => 'hist_' . $n, 'rzp_link_id' => 'plink_HIST' . str_pad((string) $n, 6, '0', STR_PAD_LEFT)]);
    }
    $before = Sc::apiCalls();
    $stats = Cron::run();
    eq($before, Sc::apiCalls());
    eq(0, array_sum($stats));
    Fixtures::resetModuleData();
});
t('a run handles at most 10 items; the rest wait for the next run', function () use ($due) {
    Fixtures::resetModuleData();
    $ids = [];
    for ($n = 0; $n < 13; $n++) {
        $ids[] = $i = Sc::invoice('30.00');
        Sc::liveLink($i);
        $due($i);
    }
    Sc::$rzp->routes = [];
    $s1 = Cron::run();
    eq(10, $s1['refreshed']);
    eq(10, Sc::$rzp->n('fetch_link'));
    $s2 = Cron::run();
    eq(3, $s2['refreshed']);
});
t('refreshed links back off: an immediate re-run does nothing', function () {
    Sc::$rzp->routes = [];
    $s = Cron::run();
    eq(0, $s['refreshed']);
    eq(0, Sc::$rzp->n('fetch_link'));
});
t('Razorpay unavailable -> cron returns quietly', function () {
    Sc::$cfg->active = false;
    $before = Sc::apiCalls();
    $s = Cron::run();
    eq($before, Sc::apiCalls());
    eq(0, array_sum($s));
    Sc::$cfg->active = true;
});
t('links created under the other environment are left alone', function () use ($due) {
    $i = Sc::invoice('30.00');
    Sc::liveLink($i);
    Capsule::table('mod_md_quickpay_links')->where('invoice_id', $i)->update(['env' => 'test']);
    $due($i);
    Sc::$rzp->routes = [];
    Cron::run();
    eq(0, Sc::$rzp->n('fetch_link'));
});
t('WHMCS\'s own AfterCronJob / DailyCronJob dispatch reaches the module and runs the same bounded pass', function () use ($due) {
    Fixtures::resetModuleData();
    $i = Sc::invoice('30.00');
    [$l] = Sc::liveLink($i);
    $due($i);
    Sc::$rzp->routes = [];
    run_hook('AfterCronJob', []);
    eq(1, Sc::$rzp->n('fetch_link'), 'cron pass ran via WHMCS dispatcher');
    Capsule::table('mod_md_quickpay_hits')->insert(['bucket' => 'old', 'window_start' => 1, 'cnt' => 1]);
    run_hook('DailyCronJob', []);
    eq(0, Capsule::table('mod_md_quickpay_hits')->where('bucket', 'old')->count(), 'daily housekeeping purged old rate-limit rows');
});
t('an exception inside a cron task never escapes into WHMCS cron', function () use ($due) {
    Fixtures::resetModuleData();
    $i = Sc::invoice('30.00');
    Sc::liveLink($i);
    $due($i);
    Services::override('transport', new class implements MdBillingSuite\QuickPay\Transport {
        public function send(string $m, string $u, ?array $j, MdBillingSuite\QuickPay\Credentials $c): MdBillingSuite\QuickPay\TransportResult { throw new RuntimeException('network exploded'); }
    });
    $s = Cron::run();
    Services::override('transport', Sc::$rzp);
    ok($s['errors'] >= 1);
    MdBillingSuite\QuickPay\HookHandlers::afterCron(); // the hook wrapper must not throw either
});

// ---------------------------------------------------------------------------------------------
group('Concurrency: many simultaneous requests for one invoice (6 real PHP processes, real MySQL locks)');
Sc::fresh();
$concInv = Sc::invoice('640.00');
$state = tempnam(sys_get_temp_dir(), 'mdqp_state');
file_put_contents($state, '');
$barrier = $state . '.go';
@unlink($barrier);
$procs = [];
$php = PHP_BINARY;
$ini = php_ini_loaded_file();
for ($w = 0; $w < 6; $w++) {
    $cmd = [$php, '-c', (string) $ini, __DIR__ . '/worker_start.php', (string) $concInv, (string) Sc::$clientId, $state, $barrier];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
    $procs[] = [$p, $pipes];
}
usleep(2500000); // let every worker boot WHMCS and park at the barrier
file_put_contents($barrier, '1');
$results = [];
foreach ($procs as [$p, $pipes]) {
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    proc_close($p);
    foreach (explode("\n", $out) as $line) {
        if (strpos($line, 'RESULT:') === 0) {
            $results[] = json_decode(substr($line, 7), true);
        }
    }
}
$remote = unserialize((string) file_get_contents($state), ['allowed_classes' => false]);
t('all 6 workers completed', fn() => eq(6, count($results), 'results: ' . json_encode($results)));
t('exactly ONE Razorpay link was created (at Razorpay)', fn() => eq(1, count($remote['links'])));
t('exactly ONE live link row exists locally', fn() => eq(1, Capsule::table('mod_md_quickpay_links')->where('invoice_id', $concInv)->where('active', 1)->count()));
t('no duplicate link rows at all', fn() => eq(1, Capsule::table('mod_md_quickpay_links')->where('invoice_id', $concInv)->count()));
t('every request got the SAME Razorpay URL (or was told to retry), never a second link', function () use ($results) {
    $urls = array_unique(array_filter(array_map(fn($r) => $r['url'] ?? null, $results)));
    eq(1, count($urls), json_encode($results));
    foreach ($results as $r) {
        ok(in_array($r['code'], ['redirect', 'busy'], true), json_encode($r));
    }
    ok(count(array_filter($results, fn($r) => $r['code'] === 'redirect')) >= 1);
});
@unlink($state);
@unlink($barrier);

Fixtures::resetModuleData();
Fixtures::purgeTestClients();
Fixtures::purgeInrIfWeCreatedIt();
Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->whereNotIn('setting', ['version', 'access'])->delete();
Settings::flush();
finish();
