<?php
/**
 * Concurrency worker: argv = stateFile barrierFile bodyFile signature
 * Delivers one webhook to the real handler after the barrier opens. Prints "RESULT:<http>:<status>".
 */
require __DIR__ . '/boot.php';

use MdBillingSuite\QuickPay\Services;

[, $stateFile, $barrier, $bodyFile, $signature] = $argv;

$rzp = new MockRazorpay();
$rzp->stateFile = $stateFile;
$rzp->latencyMs = 150;
Services::override('gatewayConfig', new MockGatewayConfig());
Services::override('transport', $rzp);

$deadline = microtime(true) + 30;
while (!file_exists($barrier) && microtime(true) < $deadline) {
    usleep(5000);
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] = $signature;
ob_start();
MdBillingSuite\QuickPay\WebhookEndpoint::handle((string) file_get_contents($bodyFile));
$out = (string) ob_get_clean();
$j = json_decode($out, true);
echo 'RESULT:', ($j['status'] ?? $out), "\n";
