<?php
/** Proves the test seam is closed in a normal (production-like) process: MDBS_TESTING is NOT defined here. */
chdir(getenv('MDQP_WHMCS_ROOT') ?: 'D:/Laragon/www/whmcs8');
require_once 'init.php';
require_once 'modules/addons/mdbillingsuite_whmcs/core/bootstrap.php';
MdBillingSuite\Core\Features::load('quick_pay');
try {
    MdBillingSuite\QuickPay\Services::override('transport', new class implements MdBillingSuite\QuickPay\Transport {
        public function send(string $m, string $u, ?array $j, MdBillingSuite\QuickPay\Credentials $c): MdBillingSuite\QuickPay\TransportResult { return new MdBillingSuite\QuickPay\TransportResult(200, []); }
    });
    echo "OVERRIDE ACCEPTED\n";
} catch (\LogicException $e) {
    echo "BLOCKED\n";
}
echo 'gateway class: ', get_class(MdBillingSuite\QuickPay\Services::gatewayConfig()), "\n";
echo 'transport class: ', get_class(MdBillingSuite\QuickPay\Services::transport()), "\n";
