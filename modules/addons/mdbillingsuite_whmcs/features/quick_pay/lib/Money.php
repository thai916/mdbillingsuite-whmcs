<?php
/**
 * MD Quick Pay — decimal-safe money helpers.
 *
 * All amounts inside the module are integer paise. Conversion from WHMCS
 * decimal strings never goes through floating point.
 */

namespace MdBillingSuite\QuickPay;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class Money
{
    /**
     * Convert a decimal string ("1234.5", "1234.50", "-3.00") into integer paise.
     * Rejects anything with sub-paise precision or non-numeric characters.
     *
     * @throws \InvalidArgumentException
     */
    public static function toPaise($value): int
    {
        if (is_int($value)) {
            return $value * 100;
        }
        if (is_float($value)) {
            // WHMCS returns decimals as strings; a float means something upstream
            // changed. Normalise to two decimals textually, never multiply.
            $value = number_format($value, 2, '.', '');
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Amount must be a decimal string');
        }
        $value = trim($value);
        if (!preg_match('/^(-)?(\d{1,13})(?:\.(\d+))?$/', $value, $m)) {
            throw new \InvalidArgumentException('Amount is not a valid decimal');
        }
        $negative = $m[1] === '-';
        $whole = $m[2];
        $fraction = $m[3] ?? '';
        if (strlen($fraction) > 2) {
            if (rtrim(substr($fraction, 2), '0') !== '') {
                throw new \InvalidArgumentException('Amount has sub-paise precision');
            }
            $fraction = substr($fraction, 0, 2);
        }
        $fraction = str_pad($fraction, 2, '0');
        $paise = ((int) $whole) * 100 + (int) $fraction;
        return $negative ? -$paise : $paise;
    }

    /** Integer paise -> plain decimal string for WHMCS APIs ("1234.50"). */
    public static function fromPaise(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $abs = abs($paise);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    /** Human display with Indian-rupee prefix, thousands separators (no locale tricks). */
    public static function display(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $abs = abs($paise);
        $whole = (string) intdiv($abs, 100);
        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        return sprintf('%sINR %s.%02d', $sign, $grouped, $abs % 100);
    }
}
