<?php
/**
 * MD Quick Pay — verified payment reconciliation.
 *
 * Nothing in a webhook payload is trusted: payment id (hint) -> Razorpay API fetch ->
 * association/amount/currency checks -> invoice lock -> ledger row (unique per payment id)
 * -> decision -> WHMCS AddInvoicePayment (only API we use to write accounting).
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class PaymentProcessor
{
    private const T = 'mod_md_quickpay_payments';
    public const FINAL_STATES = ['applied', 'applied_externally', 'test_recorded', 'resolved', 'needs_review'];

    /** Invoice ids whose WHMCS hooks are firing because *we* applied a payment. */
    private static array $applying = [];

    public static function isApplying(int $invoiceId): bool
    {
        return isset(self::$applying[$invoiceId]);
    }

    public static function get(int $id): ?object
    {
        return Capsule::table(self::T)->where('id', $id)->first() ?: null;
    }

    private static function update(int $id, array $fields): ?object
    {
        $fields['updated_at'] = LinkService::ts();
        Capsule::table(self::T)->where('id', $id)->update($fields);
        return self::get($id);
    }

    /**
     * @return string ledger state, or 'pending' (not captured yet) / 'ignored' (not ours)
     * @throws RetryLater when Razorpay cannot be read right now
     */
    public static function process(?object $link, string $paymentId, RazorpayClient $client): string
    {
        if (!$link || !preg_match('/^pay_[A-Za-z0-9]{6,32}$/', $paymentId)) {
            return 'ignored';
        }
        $existing = Capsule::table(self::T)->where('rzp_payment_id', $paymentId)->first();
        if ($existing && in_array($existing->state, self::FINAL_STATES, true)) {
            return (string) $existing->state; // idempotent
        }

        $res = $client->fetchPayment($paymentId);
        Log::api('fetch_payment', ['payment' => $paymentId], ['kind' => $res->kind, 'status' => $res->status]);
        if (!$res->ok()) {
            throw new RetryLater('Payment could not be fetched (' . $res->kind . ')');
        }
        $p = $res->data;
        if (($p['id'] ?? null) !== $paymentId) {
            return 'ignored';
        }
        if (($p['status'] ?? '') !== 'captured' || ($p['captured'] ?? false) !== true) {
            return 'pending'; // authorised/failed/refunded-before-capture: not money we may book
        }
        if ($link->rzp_order_id === null || $link->rzp_order_id === '') {
            throw new RetryLater('Link order id not known yet; cannot verify payment association');
        }
        if (($p['order_id'] ?? null) !== $link->rzp_order_id) {
            Log::activity("Payment {$paymentId} is not associated with link {$link->rzp_link_id}; ignored.");
            return 'ignored';
        }
        $amount = $p['amount'] ?? null;
        if (!is_int($amount) || $amount <= 0) {
            return 'ignored';
        }
        $fee = (isset($p['fee']) && is_int($p['fee']) && $p['fee'] >= 0 && $p['fee'] <= $amount) ? $p['fee'] : null;
        $capturedAt = (isset($p['created_at']) && is_int($p['created_at']) && $p['created_at'] > 0) ? $p['created_at'] : Services::now();
        $currency = strtoupper((string) ($p['currency'] ?? ''));

        $invoiceId = (int) $link->invoice_id;
        return Lock::invoice($invoiceId, function () use ($link, $paymentId, $amount, $fee, $capturedAt, $currency, $invoiceId) {
            return self::finalize($link, $paymentId, $amount, $fee, $capturedAt, $currency, $invoiceId);
        });
    }

    private static function finalize(object $link, string $paymentId, int $amount, ?int $fee, int $capturedAt, string $currency, int $invoiceId): string
    {
        $row = Capsule::table(self::T)->where('rzp_payment_id', $paymentId)->first();
        if ($row && in_array($row->state, self::FINAL_STATES, true)) {
            return (string) $row->state;
        }
        if (!$row) {
            // Preserve the verified payment first, whatever happens next.
            Capsule::table(self::T)->insertOrIgnore([
                'rzp_payment_id' => $paymentId, 'link_id' => (int) $link->id, 'invoice_id' => $invoiceId,
                'rzp_link_id' => $link->rzp_link_id, 'amount_paise' => $amount, 'fee_paise' => $fee,
                'currency' => $currency !== '' ? substr($currency, 0, 3) : 'INR', 'env' => $link->env,
                'captured_at' => date('Y-m-d H:i:s', $capturedAt), 'state' => 'processing',
                'created_at' => LinkService::ts(), 'updated_at' => LinkService::ts(),
            ]);
            $row = Capsule::table(self::T)->where('rzp_payment_id', $paymentId)->first();
            if (!$row) {
                throw new RetryLater('Ledger row could not be created');
            }
        }
        if (in_array($row->state, self::FINAL_STATES, true)) {
            return (string) $row->state;
        }

        $creds = Services::gatewayConfig()->credentials();
        $facts = InvoiceService::facts($invoiceId);
        [$action, $reason] = PaymentDecision::decide([
            'linkEnv' => $link->env,
            'currentEnv' => $creds ? $creds->env() : 'unknown',
            'applyTestPayments' => Settings::applyTestPayments(),
            'invoiceId' => $invoiceId,
            'linkClientId' => (int) $link->client_id,
            'linkAmountPaise' => (int) $link->amount_paise,
            'linkCurrency' => (string) $link->currency,
            'capturedPaise' => $amount,
            'capturedCurrency' => $currency,
            'invoice' => $facts,
            'existingTxn' => InvoiceService::existingTransaction($paymentId),
        ]);

        switch ($action) {
            case PaymentDecision::TEST_RECORD:
                return self::finish($row, $link, 'test_recorded', $reason);
            case PaymentDecision::EXTERNAL:
                // If we had already started applying, the matching transaction is ours (crash recovery).
                $started = $row->apply_started_at !== null;
                if ($started && $facts['found'] && $facts['status'] === 'Unpaid' && $facts['balancePaise'] <= 0) {
                    // Crash left the accounting entry in place but WHMCS never marked the invoice Paid.
                    Log::activity("Payment {$paymentId} is recorded on invoice #{$invoiceId} but the invoice is not marked Paid; needs review.");
                    return self::finish($row, $link, 'needs_review', 'Transaction recorded but invoice is not marked Paid', $paymentId);
                }
                return self::finish($row, $link, $started ? 'applied' : 'applied_externally', $reason, $paymentId);
            case PaymentDecision::REVIEW:
                Log::activity("Payment {$paymentId} (" . Money::display($amount) . ") for invoice #{$invoiceId} needs review: {$reason}");
                return self::finish($row, $link, 'needs_review', $reason);
            default:
                return self::apply($row, $link, $facts, $amount, $fee, $capturedAt, $invoiceId);
        }
    }

    private static function apply(object $row, object $link, array $facts, int $amount, ?int $fee, int $capturedAt, int $invoiceId): string
    {
        $paymentId = (string) $row->rzp_payment_id;
        self::update((int) $row->id, ['apply_started_at' => LinkService::ts(), 'apply_attempts' => (int) $row->apply_attempts + 1]);

        self::$applying[$invoiceId] = true;
        try {
            $r = localAPI('AddInvoicePayment', [
                'invoiceid' => $invoiceId,
                'transid' => $paymentId,
                'gateway' => Services::gatewayConfig()->moduleName(),
                'date' => date('Y-m-d H:i:s', $capturedAt),
                'amount' => Money::fromPaise($amount),
                'fees' => Money::fromPaise($fee ?? 0),
            ]);
        } catch (\Throwable $e) {
            $r = ['result' => 'error', 'message' => 'exception ' . get_class($e)];
        } finally {
            unset(self::$applying[$invoiceId]);
        }

        if (!is_array($r) || ($r['result'] ?? '') !== 'success') {
            $msg = 'AddInvoicePayment failed: ' . substr((string) ($r['message'] ?? 'unknown'), 0, 120);
            Log::activity("Payment {$paymentId} for invoice #{$invoiceId}: {$msg}");
            return self::finish($row, $link, 'needs_review', $msg);
        }

        $tx = InvoiceService::existingTransaction($paymentId);
        if (!$tx || $tx['invoiceId'] !== $invoiceId || $tx['amountPaise'] !== $amount) {
            return self::finish($row, $link, 'needs_review', 'Accounting entry not found after AddInvoicePayment', $paymentId);
        }
        $after = InvoiceService::facts($invoiceId);
        if ($facts['balancePaise'] === $amount && $after['status'] !== 'Paid') {
            return self::finish($row, $link, 'needs_review', 'Payment recorded but invoice is not marked Paid', $paymentId);
        }
        Log::activity("Payment {$paymentId} (" . Money::display($amount) . ") applied to invoice #{$invoiceId}.");
        return self::finish($row, $link, 'applied', '', $paymentId);
    }

    private static function finish(object $row, object $link, string $state, string $reason, ?string $transId = null): string
    {
        $fields = ['state' => $state, 'review_reason' => $reason !== '' ? substr($reason, 0, 255) : null];
        if (in_array($state, ['applied', 'applied_externally'], true)) {
            $fields['applied_at'] = LinkService::ts();
            $fields['whmcs_transid'] = $transId;
        }
        self::update((int) $row->id, $fields);
        Capsule::table('mod_md_quickpay_links')->where('id', $link->id)->update([
            'recon_status' => $state === 'needs_review' ? 'review' : ($state === 'test_recorded' ? 'test' : 'applied'),
            'updated_at' => LinkService::ts(),
        ]);
        return $state;
    }

    // ------------------------------------------------------------------ recovery / admin

    /** Re-run a ledger row (used by cron for stuck 'processing' rows and by the admin Retry action). */
    public static function reprocess(int $ledgerId, bool $reopenReview = false): string
    {
        $row = self::get($ledgerId);
        if (!$row) {
            return 'ignored';
        }
        if ($reopenReview && $row->state === 'needs_review') {
            // Only rows that were never booked may be re-opened (no transaction id recorded).
            if (InvoiceService::existingTransaction((string) $row->rzp_payment_id) === null) {
                $row = self::update($ledgerId, ['state' => 'processing', 'review_reason' => null]);
            }
        }
        if ($row->state !== 'processing') {
            return (string) $row->state;
        }
        $client = Services::client();
        $link = LinkService::get((int) $row->link_id);
        if (!$client || !$link) {
            throw new RetryLater('Razorpay unavailable');
        }
        return self::process($link, (string) $row->rzp_payment_id, $client);
    }

    /** Administrator acknowledges a flagged payment that was handled manually. */
    public static function markResolved(int $ledgerId, int $adminId, string $note): bool
    {
        $row = self::get($ledgerId);
        if (!$row || $row->state !== 'needs_review') {
            return false;
        }
        self::update($ledgerId, [
            'state' => 'resolved', 'resolved_by' => $adminId, 'resolved_at' => LinkService::ts(),
            'review_reason' => substr(trim($note) !== '' ? $note : (string) $row->review_reason, 0, 255),
        ]);
        Log::activity("Payment {$row->rzp_payment_id} (invoice #{$row->invoice_id}) marked resolved by admin #{$adminId}.");
        return true;
    }
}
