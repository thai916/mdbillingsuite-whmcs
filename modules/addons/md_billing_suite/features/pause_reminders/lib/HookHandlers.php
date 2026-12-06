<?php
/**
 * MD Pause Reminders - handlers registered by hooks.php.
 *
 * Every handler swallows its own exceptions: a failure in this addon must never
 * break core WHMCS invoice, payment or cron processing.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class HookHandlers
{
    private static function fail(string $where, \Throwable $e): void
    {
        if (function_exists('logActivity')) {
            logActivity('MD Pause Reminders: ' . $where . ' failed - ' . Support::truncate($e->getMessage(), 200));
        }
    }

    /** InvoicePaid / InvoiceCancelled / InvoiceRefunded */
    public static function invoiceClosed(array $vars, string $reason): void
    {
        try {
            $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
            if ($invoiceId > 0) {
                Container::reminders()->cleanupInvoice($invoiceId, $reason);
            }
        } catch (\Throwable $e) {
            self::fail('invoice cleanup (' . $reason . ')', $e);
        }
    }

    public static function invoiceUnpaid(array $vars): void
    {
        try {
            $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
            if ($invoiceId > 0) {
                Container::reminders()->onInvoiceReopened($invoiceId);
            }
        } catch (\Throwable $e) {
            self::fail('invoice reopen check', $e);
        }
    }

    public static function invoiceSplit(array $vars): void
    {
        try {
            $original = isset($vars['originalinvoiceid']) ? (int) $vars['originalinvoiceid'] : 0;
            $new = isset($vars['newinvoiceid']) ? (int) $vars['newinvoiceid'] : 0;
            if ($original > 0) {
                Container::reminders()->onInvoiceSplit($original, $new);
            }
        } catch (\Throwable $e) {
            self::fail('invoice split handling', $e);
        }
    }

    public static function dailyCron(): void
    {
        try {
            if (!Schema::tablesExist()) {
                return;
            }
            Container::reminders()->reconcile();
        } catch (\Throwable $e) {
            self::fail('daily reconciliation', $e);
        }
    }

    /**
     * AdminInvoicesControlsOutput: a read-only status panel with links to the
     * per-invoice addon page. No forms are rendered here (the hook output sits
     * inside WHMCS' own invoice form and nested forms are invalid HTML).
     */
    public static function invoicePanel(array $vars): string
    {
        try {
            $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
            if ($invoiceId <= 0 || !WhmcsGateway::adminHasAccess(WhmcsGateway::currentAdminId())) {
                return '';
            }
            $record = Capsule::table(Schema::T_RECORDS)->where('invoice_id', $invoiceId)->first();
            $protected = (int) Capsule::table(Schema::T_SERVICES)
                ->where('invoice_id', $invoiceId)
                ->whereIn('protection_status', array('active', 'pending'))
                ->count();

            $link = 'addonmodules.php?module=' . Support::MODULE . '&feature=pause_reminders&action=invoice&invoiceid=' . $invoiceId;
            $paused = $record !== null && (int) $record->reminders_paused === 1;
            $status = $record === null ? 'none' : (string) $record->status;

            if ($paused) {
                $badge = '<span class="label label-warning">' . Support::h(Lang::t('panel.paused')) . '</span>';
            } elseif ($status === 'resumed') {
                $badge = '<span class="label label-info">' . Support::h(Lang::t('panel.resumed')) . '</span>';
            } elseif ($status === 'completed') {
                $badge = '<span class="label label-default">' . Support::h(Lang::t('panel.completed')) . '</span>';
            } else {
                $badge = '<span class="label label-success">' . Support::h(Lang::t('panel.active')) . '</span>';
            }
            $html = '<div style="margin:10px 0;padding:10px 12px;border:1px solid #ddd;border-left:4px solid #f0ad4e;background:#fafafa;">'
                . '<strong>' . Support::h(Lang::t('panel.title')) . '</strong> &nbsp; '
                . Support::h(Lang::t('panel.reminders')) . ': ' . $badge;
            if ($protected > 0) {
                $html .= ' &nbsp; ' . Support::h(Lang::t('panel.hosting_protected', array('count' => $protected)));
            }
            $html .= '<br /><a class="btn btn-default btn-sm" style="margin-top:6px" href="' . Support::h($link) . '">'
                . Support::h(Lang::t($paused ? 'panel.manage' : 'panel.configure')) . '</a>';
            if ($paused) {
                $html .= ' <a class="btn btn-success btn-sm" style="margin-top:6px" href="' . Support::h(
                    'addonmodules.php?module=' . Support::MODULE . '&feature=pause_reminders&action=resume&invoiceid=' . $invoiceId
                ) . '">' . Support::h(Lang::t('panel.resume')) . '</a>';
            }
            $html .= '</div>';
            return $html;
        } catch (\Throwable $e) {
            self::fail('invoice panel', $e);
            return '';
        }
    }
}
