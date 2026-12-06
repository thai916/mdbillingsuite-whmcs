<?php
/**
 * Scenario helpers for WHMCS-runtime tests. Test-only, never packaged.
 */

use MdBillingSuite\QuickPay\LinkService;
use MdBillingSuite\QuickPay\PaymentProcessor;
use MdBillingSuite\QuickPay\Services;
use MdBillingSuite\QuickPay\TokenService;
use WHMCS\Database\Capsule;

final class Sc
{
    public static MockGatewayConfig $cfg;
    public static MockRazorpay $rzp;
    public static int $clientId = 0;

    /**
     * Fresh scenario: module data reset, mock gateway config + mock Razorpay installed.
     * @param array $o env (live|test), enabled (bool), applyTest (bool), allowTest (bool)
     */
    public static function fresh(array $o = []): void
    {
        Services::resetOverrides();
        self::$cfg = new MockGatewayConfig();
        self::$cfg->env = $o['env'] ?? 'live';
        self::$rzp = new MockRazorpay();
        Services::override('gatewayConfig', self::$cfg);
        Services::override('transport', self::$rzp);
        Services::override('now', time());
        self::$rzp->now = Services::now();
        Fixtures::resetModuleData();
        Fixtures::setSetting('enabled', ($o['enabled'] ?? true) ? 'on' : '');
        Fixtures::setSetting('allow_insecure_http', 'on'); // local WHMCS SystemURL is http://
        Fixtures::setSetting('allow_test_keys', ($o['allowTest'] ?? false) ? 'on' : '');
        Fixtures::setSetting('apply_test_payments', ($o['applyTest'] ?? false) ? 'on' : '');
        Fixtures::setSetting('expiry_days', '30');
        if (self::$clientId === 0 || !Capsule::table('tblclients')->where('id', self::$clientId)->exists()) {
            self::$clientId = Fixtures::newClient('INR');
        }
    }

    public static function invoice(string $amount = '500.00', string $gateway = 'razorpay', ?int $client = null): int
    {
        return Fixtures::newInvoice($client ?? self::$clientId, $amount, $gateway);
    }

    public static function advance(int $seconds): void
    {
        Services::override('now', Services::now() + $seconds);
        self::$rzp->now = Services::now();
    }

    public static function start(int $invoiceId, ?int $clientId = null): array
    {
        return LinkService::startPayment($invoiceId, $clientId ?? self::$clientId);
    }

    public static function link(int $invoiceId): ?object
    {
        return Capsule::table('mod_md_quickpay_links')->where('invoice_id', $invoiceId)->orderBy('id', 'desc')->first() ?: null;
    }

    public static function links(int $invoiceId): array
    {
        return Capsule::table('mod_md_quickpay_links')->where('invoice_id', $invoiceId)->orderBy('id')->get()->all();
    }

    public static function ledger(string $paymentId): ?object
    {
        return Capsule::table('mod_md_quickpay_payments')->where('rzp_payment_id', $paymentId)->first() ?: null;
    }

    public static function txCount(string $paymentId): int
    {
        return (int) Capsule::table('tblaccounts')->where('transid', $paymentId)->count();
    }

    public static function inv(int $id): array
    {
        return MdBillingSuite\QuickPay\InvoiceService::facts($id);
    }

    /** Create the invoice's live link through the guest flow and return [row, url]. */
    public static function liveLink(int $invoiceId): array
    {
        $r = self::start($invoiceId);
        if ($r['code'] !== 'redirect') {
            throw new RuntimeException('expected redirect, got ' . json_encode($r));
        }
        return [self::link($invoiceId), $r['url']];
    }

    /**
     * Deliver a webhook to the real handler body in-process and return its result string
     * (ok | ignored | retry | invalid_signature | ...). HTTP status codes cannot be observed in
     * the CLI (http_response_code() is unavailable there) and are asserted over real HTTP in r05.
     */
    public static function webhook(string $body, ?string $signature = null, ?string $secret = null): string
    {
        $secret = $secret ?? MdBillingSuite\QuickPay\Secrets::get('webhook_secret');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] = $signature ?? hash_hmac('sha256', $body, (string) $secret);
        ob_start();
        MdBillingSuite\QuickPay\WebhookEndpoint::handle($body);
        $out = (string) ob_get_clean();
        $j = json_decode($out, true);
        return (string) ($j['status'] ?? $out);
    }

    public static function event(string $event, string $linkId, ?string $paymentId = null, ?string $signature = null): string
    {
        return self::webhook(self::$rzp->webhookBody($event, $linkId, $paymentId), $signature);
    }

    /** Count calls that would have gone to Razorpay for a given verb+path prefix. */
    public static function apiCalls(string $prefix = ''): int
    {
        return $prefix === '' ? count(self::$rzp->calls) : self::$rzp->count($prefix);
    }
}
