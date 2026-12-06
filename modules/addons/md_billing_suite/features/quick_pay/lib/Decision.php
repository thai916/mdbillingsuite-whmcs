<?php
/**
 * MD Quick Pay — pure decision logic (no database, no WHMCS, fully unit-tested).
 *
 * Eligibility: may this invoice be paid online through MD Quick Pay?
 * PaymentDecision: what to do with a verified, captured Razorpay payment?
 */

namespace MdBillingSuite\QuickPay;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class Eligibility
{
    public const OK = 'ok';
    public const NOT_FOUND = 'not_found';
    public const PAID = 'paid';
    public const NOT_PAYABLE = 'not_payable';
    public const WRONG_GATEWAY = 'wrong_gateway';
    public const CURRENCY = 'currency';
    public const NO_BALANCE = 'no_balance';

    /**
     * @param array $f invoice facts: found(bool), status, paymentMethod, currency, balancePaise
     */
    public static function check(array $f, string $gatewayModule): string
    {
        if (empty($f['found'])) {
            return self::NOT_FOUND;
        }
        $status = (string) ($f['status'] ?? '');
        if ($status === 'Paid') {
            return self::PAID;
        }
        // "Overdue" is a display state computed from the due date; an unpaid invoice
        // past its due date is still stored as "Unpaid" and stays payable.
        if ($status !== 'Unpaid' && $status !== 'Overdue') {
            return self::NOT_PAYABLE;
        }
        if (strtolower((string) ($f['paymentMethod'] ?? '')) !== strtolower($gatewayModule)) {
            return self::WRONG_GATEWAY;
        }
        if (strtoupper((string) ($f['currency'] ?? '')) !== 'INR') {
            return self::CURRENCY;
        }
        if ((int) ($f['balancePaise'] ?? 0) <= 0) {
            return self::NO_BALANCE;
        }
        return self::OK;
    }
}

final class PaymentDecision
{
    public const APPLY = 'apply';
    public const EXTERNAL = 'external';      // identical WHMCS transaction already exists
    public const REVIEW = 'review';          // keep in ledger, needs an administrator
    public const TEST_RECORD = 'test_record'; // test-mode payment, never touches accounting

    /**
     * @param array $in
     *   linkEnv, currentEnv, applyTestPayments(bool),
     *   linkClientId, linkAmountPaise, linkCurrency,
     *   capturedPaise, capturedCurrency,
     *   invoice: found, userId, status, currency, balancePaise,
     *   existingTxn: null | [invoiceId(int), amountPaise(int)]
     * @return array{0:string,1:string} [action, reason]
     */
    public static function decide(array $in): array
    {
        $captured = (int) $in['capturedPaise'];
        $inv = $in['invoice'];

        if (strtoupper((string) $in['capturedCurrency']) !== 'INR') {
            return [self::REVIEW, 'Captured currency is not INR'];
        }
        if ($captured <= 0) {
            return [self::REVIEW, 'Captured amount is not positive'];
        }

        if ($in['linkEnv'] === 'test') {
            if ($in['currentEnv'] !== 'test') {
                return [self::REVIEW, 'Test-mode payment seen while live keys are active'];
            }
            if (empty($in['applyTestPayments'])) {
                return [self::TEST_RECORD, 'Test-mode payment recorded only'];
            }
        } elseif ($in['currentEnv'] !== $in['linkEnv']) {
            return [self::REVIEW, 'Link environment does not match active Razorpay keys'];
        }

        if (is_array($in['existingTxn'])) {
            $t = $in['existingTxn'];
            if (!empty($inv['found']) && (int) $t['invoiceId'] === (int) ($in['invoiceId'] ?? 0) && (int) $t['amountPaise'] === $captured) {
                return [self::EXTERNAL, 'Matching WHMCS transaction already exists'];
            }
            return [self::REVIEW, 'A WHMCS transaction with this id exists but invoice/amount differ'];
        }

        if (empty($inv['found'])) {
            return [self::REVIEW, 'Invoice no longer exists'];
        }
        if ((int) $inv['userId'] !== (int) $in['linkClientId']) {
            return [self::REVIEW, 'Invoice owner changed since the link was issued'];
        }
        if ((string) $inv['status'] !== 'Unpaid' && (string) $inv['status'] !== 'Overdue') {
            return [self::REVIEW, 'Invoice status is ' . $inv['status']];
        }
        if (strtoupper((string) $inv['currency']) !== 'INR') {
            return [self::REVIEW, 'Invoice currency is not INR'];
        }
        $balance = (int) $inv['balancePaise'];
        if ($balance <= 0) {
            return [self::REVIEW, 'Invoice has no outstanding balance'];
        }
        if ($captured > $balance) {
            return [self::REVIEW, 'Captured amount exceeds the outstanding balance (overpayment)'];
        }
        if ($captured !== (int) $in['linkAmountPaise']) {
            return [self::REVIEW, 'Captured amount differs from the payment link amount'];
        }
        return [self::APPLY, 'Verified payment within outstanding balance'];
    }
}
