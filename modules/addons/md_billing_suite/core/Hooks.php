<?php
/**
 * MD Billing Suite - hook handlers: one registration per WHMCS hook, per-feature isolation
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
final class Hooks
{
    private static function pr(string $class)
    {
        return '\\MdBillingSuite\\PauseReminders\\' . $class;
    }

    private static function qp(string $class)
    {
        return '\\MdBillingSuite\\QuickPay\\' . $class;
    }

    /** Reminder suppression first (aborts only that email); otherwise Quick Pay supplies {$md_payment_url}. */
    public static function emailPreSend($vars): array
    {
        $vars = is_array($vars) ? $vars : array();
        $r = Features::run('pause_reminders', function () use ($vars) {
            $c = self::pr('EmailGuard');
            return $c::handle($vars);
        }, array());
        if (!is_array($r)) {
            $r = array();
        }
        if (!empty($r['abortsend'])) {
            return $r;
        }
        $q = Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            return $c::emailPreSend($vars);
        }, array());
        return is_array($q) ? array_merge($r, $q) : $r;
    }

    public static function emailTplMergeFields($vars): array
    {
        $r = Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            return $c::emailTplMergeFields((array) $vars);
        }, array());
        return is_array($r) ? $r : array();
    }

    /** InvoicePaid / InvoiceCancelled / InvoiceRefunded. Each feature is independent; no API calls. */
    public static function invoiceClosed($vars, string $reason): void
    {
        $vars = (array) $vars;
        Features::run('pause_reminders', function () use ($vars, $reason) {
            $c = self::pr('HookHandlers');
            $c::invoiceClosed($vars, $reason);
        });
        Features::run('quick_pay', function () use ($vars, $reason) {
            $c = self::qp('HookHandlers');
            $c::invoiceObsolete($vars, 'invoice_' . $reason);
        });
    }

    public static function invoiceUnpaid($vars): void
    {
        Features::run('pause_reminders', function () use ($vars) {
            $c = self::pr('HookHandlers');
            $c::invoiceUnpaid((array) $vars);
        });
    }

    public static function invoiceSplit($vars): void
    {
        Features::run('pause_reminders', function () use ($vars) {
            $c = self::pr('HookHandlers');
            $c::invoiceSplit((array) $vars);
        });
    }

    public static function invoiceGatewayChanged($vars): void
    {
        Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            $c::invoiceObsolete((array) $vars, 'gateway_changed');
        });
    }

    public static function invoiceAmountMaybeChanged($vars): void
    {
        Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            $c::invoiceAmountMaybeChanged((array) $vars);
        });
    }

    public static function afterCron(): void
    {
        Features::run('quick_pay', function () {
            $c = self::qp('HookHandlers');
            $c::afterCron();
        });
    }

    public static function dailyCron(): void
    {
        try {
            if (Kv::tableExists()) {
                Kv::set('heartbeat', date('Y-m-d H:i:s'));
            }
        } catch (\Throwable $e) {
            // never interfere with the WHMCS cron
        }
        Features::run('pause_reminders', function () {
            $c = self::pr('HookHandlers');
            $c::dailyCron();
        });
        Features::run('quick_pay', function () {
            $c = self::qp('HookHandlers');
            $c::dailyCron();
        });
    }

    /** One coherent panel on the admin invoice page. */
    public static function adminInvoicesControls($vars): string
    {
        $vars = (array) $vars;
        $pr = Features::run('pause_reminders', function () use ($vars) {
            $c = self::pr('HookHandlers');
            return $c::invoicePanel($vars);
        }, '');
        $qp = Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            return $c::adminInvoiceControls($vars);
        }, '');
        $pr = is_string($pr) ? $pr : '';
        $qp = is_string($qp) ? $qp : '';
        if ($pr === '' && $qp === '') {
            return '';
        }
        return '<div class="mdbs-invoice-panel" style="margin:10px 0"><div style="font-weight:bold;margin-bottom:2px">MD Billing Suite</div>' . $pr . $qp . '</div>';
    }
}