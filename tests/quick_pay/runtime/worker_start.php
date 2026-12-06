<?php
/**
 * Concurrency worker: argv = invoiceId clientId stateFile barrierFile
 * Waits for the barrier file, then asks MD Quick Pay to start a payment. Prints one JSON line.
 */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\LinkService;
use MdBillingSuite\QuickPay\Services;

[, $invoiceId, $clientId, $stateFile, $barrier] = $argv;

$cfg = new MockGatewayConfig();
$rzp = new MockRazorpay();
$rzp->stateFile = $stateFile;
$rzp->latencyMs = 350; // widen the race window
Services::override('gatewayConfig', $cfg);
Services::override('transport', $rzp);

$deadline = microtime(true) + 30;
while (!file_exists($barrier) && microtime(true) < $deadline) {
    usleep(5000);
}
$r = LinkService::startPayment((int) $invoiceId, (int) $clientId);
echo "RESULT:" . json_encode($r) . "\n";
