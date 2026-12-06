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

    private static $panelShown = false;

    /** One coherent panel on the admin invoice page (classic invoices.php page: AdminInvoicesControlsOutput). */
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
        self::$panelShown = true;
        return '<div class="mdbs-invoice-panel" style="margin:10px 0"><div style="font-weight:bold;margin-bottom:2px">MD Billing Suite for WHMCS</div>' . $pr . $qp . '</div>';
    }

    /**
     * WHMCS 8.13 renders invoices on the routed page /admin/billing/invoice/{id}, which does not dispatch
     * AdminInvoicesControlsOutput (verified on 8.13.1). The documented AdminAreaFooterOutput hook is used there instead:
     * the same panel is emitted hidden and moved under the page heading. Never both on one request.
     */
    public static function adminFooter($vars): string
    {
        try {
            if (self::$panelShown) {
                return '';
            }
            $route = isset($_GET['rp']) ? (string) $_GET['rp'] : '';
            if (!preg_match('#^/admin/billing/invoice/(\d+)(?:/|$)#', $route, $m)) {
                return '';
            }
            $userId = (int) \WHMCS\Database\Capsule::table('tblinvoices')->where('id', (int) $m[1])->value('userid');
            $panel = self::adminInvoicesControls(array('invoiceid' => (int) $m[1], 'userid' => $userId));
            if ($panel === '') {
                return '';
            }
            $js = <<<'JS'
<script>(function(){var h=document.getElementById("mdbs-panel-holder");if(!h){return;}
var p=h.firstElementChild;var t=document.querySelector(".contentarea h1")||document.querySelector(".contentarea");
if(p&&t&&t.parentNode){t.parentNode.insertBefore(p,t.nextSibling);h.parentNode.removeChild(h);}else{h.style.display="block";}})();</script>
JS;
            return '<div id="mdbs-panel-holder" style="display:none">' . $panel . '</div>' . $js;
        } catch (\Throwable $e) {
            return '';
        }
    }
}
