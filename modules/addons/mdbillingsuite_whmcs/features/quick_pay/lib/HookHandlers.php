<?php
/**
 * MD Quick Pay — WHMCS hook handlers. Every handler is exception-safe: an error here
 * must never stop an email from being sent or an invoice from being processed.
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class HookHandlers
{
    private static array $invoiceTemplates = [];

    private static function isInvoiceTemplate(string $name): bool
    {
        if (!array_key_exists($name, self::$invoiceTemplates)) {
            self::$invoiceTemplates[$name] = Capsule::table('tblemailtemplates')
                ->where('name', $name)->where('type', 'invoice')->exists();
        }
        return self::$invoiceTemplates[$name];
    }

    /** EmailPreSend: supply {$md_payment_url} for invoice templates. Local work only, no Razorpay call. */
    public static function emailPreSend(array $vars): array
    {
        try {
            $name = (string) ($vars['messagename'] ?? '');
            $invoiceId = (int) ($vars['relid'] ?? 0);
            if ($name === '' || $invoiceId <= 0 || !self::isInvoiceTemplate($name)) {
                return [];
            }
            $empty = ['md_payment_url' => '']; // defined for every invoice email so {if $md_payment_url} works
            if (!Settings::enabled()) {
                return $empty;
            }
            $creds = Services::gatewayConfig()->credentials();
            if ($creds === null || ($creds->env() === 'test' && !Settings::allowTestKeys())) {
                return $empty;
            }
            $facts = InvoiceService::facts($invoiceId);
            if (InvoiceService::eligibility($facts) !== Eligibility::OK) {
                return $empty;
            }
            $token = TokenService::tokenFor($invoiceId, $facts['userId']);
            $url = $token !== null ? Urls::pay($token) : null;
            return ['md_payment_url' => $url ?? ''];
        } catch (\Throwable $e) {
            return ['md_payment_url' => ''];
        }
    }

    public static function emailTplMergeFields(array $vars): array
    {
        if (($vars['type'] ?? '') !== 'invoice') {
            return [];
        }
        return ['md_payment_url' => 'MD Quick Pay: permanent guest payment URL (empty when the invoice is not payable online)'];
    }

    /** Invoice became paid/cancelled/refunded/moved gateway: queue cancellation (DB only). */
    public static function invoiceObsolete(array $vars, string $reason): void
    {
        try {
            $id = (int) ($vars['invoiceid'] ?? 0);
            if ($id <= 0 || PaymentProcessor::isApplying($id) || !Settings::isInstalled()) {
                return;
            }
            if ($reason === 'gateway_changed' && strtolower((string) ($vars['paymentmethod'] ?? '')) === strtolower(Services::gatewayConfig()->moduleName())) {
                return;
            }
            LinkService::markObsolete($id, $reason);
        } catch (\Throwable $e) {
            // never interfere with WHMCS
        }
    }

    /** Totals/payments changed: queue cancellation only if a live link no longer matches the balance. */
    public static function invoiceAmountMaybeChanged(array $vars): void
    {
        try {
            $id = (int) ($vars['invoiceid'] ?? 0);
            if ($id <= 0 || PaymentProcessor::isApplying($id) || !Settings::isInstalled()) {
                return;
            }
            $live = LinkService::liveLink($id);
            if (!$live || !in_array($live->status, ['created', 'partially_paid', 'creating', 'uncertain'], true)) {
                return;
            }
            $facts = InvoiceService::facts($id);
            if (!$facts['found'] || $facts['status'] !== 'Unpaid' || $facts['balancePaise'] !== (int) $live->amount_paise) {
                LinkService::markObsolete($id, 'amount_changed');
            }
        } catch (\Throwable $e) {
        }
    }

    public static function afterCron(): void
    {
        try {
            Cron::run();
        } catch (\Throwable $e) {
            Log::activity('Cron failed: ' . get_class($e));
        }
    }

    public static function dailyCron(): void
    {
        try {
            Cron::daily();
        } catch (\Throwable $e) {
        }
    }

    /** AdminInvoicesControlsOutput: show the permanent URL on the invoice page (no template edits). */
    public static function adminInvoiceControls(array $vars): string
    {
        try {
            $id = (int) ($vars['invoiceid'] ?? 0);
            if ($id <= 0 || !Settings::isInstalled()) {
                return '';
            }
            $manage = 'addonmodules.php?module=mdbillingsuite_whmcs&feature=quick_pay&invoice=' . $id;
            $facts = InvoiceService::facts($id);
            $code = InvoiceService::eligibility($facts);
            $html = '<div class="mdqp-box" style="margin:10px 0;padding:10px 12px;border:1px solid #ddd;border-radius:4px;background:#fafafa">'
                . '<strong>MD Quick Pay</strong> ';
            if (!Settings::enabled()) {
                return $html . '<span class="text-muted">— new payment links are disabled.</span> <a href="' . Security::e($manage) . '">Manage</a></div>';
            }
            if ($code !== Eligibility::OK) {
                $why = ['paid' => 'invoice is paid', 'not_payable' => 'invoice status is not payable', 'wrong_gateway' => 'payment method is not Razorpay',
                    'currency' => 'client currency is not INR', 'no_balance' => 'nothing outstanding', 'not_found' => 'invoice not found'][$code] ?? $code;
                return $html . '<span class="text-muted">— no payment URL (' . Security::e($why) . ').</span> <a href="' . Security::e($manage) . '">Manage</a></div>';
            }
            $token = TokenService::tokenFor($id, $facts['userId']);
            $url = $token !== null ? Urls::pay($token) : null;
            if ($url === null) {
                $status = TokenService::status($id) === 'revoked' ? 'URL revoked' : 'URL unavailable (HTTPS required or secrets missing)';
                return $html . '<span class="text-muted">— ' . Security::e($status) . '.</span> <a href="' . Security::e($manage) . '">Manage</a></div>';
            }
            $fieldId = 'mdqp-url-' . $id;
            $wa = 'https://wa.me/?text=' . rawurlencode('Payment link for invoice #' . $id . ': ' . $url);
            return $html . '<br><input type="text" id="' . $fieldId . '" class="form-control input-inline" style="width:70%;display:inline-block" readonly value="' . Security::e($url) . '"> '
                . '<button type="button" class="btn btn-default btn-sm" onclick="var f=document.getElementById(\'' . $fieldId . '\');f.select();document.execCommand(\'copy\');">Copy</button> '
                . '<a class="btn btn-default btn-sm" target="_blank" rel="noopener noreferrer" href="' . Security::e($wa) . '">Share on WhatsApp</a> '
                . '<a href="' . Security::e($manage) . '">Manage</a></div>';
        } catch (\Throwable $e) {
            return '';
        }
    }
}
