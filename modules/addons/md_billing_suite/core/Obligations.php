<?php
/**
 * MD Billing Suite - outstanding financial / hosting obligations per feature
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
/**
 * Read-only counters. A feature may only become "inactive" and the suite may only be deactivated
 * when these are zero. Plain table queries: they work even if the feature code cannot be loaded.
 */
final class Obligations
{
    private static function has(string $table): bool
    {
        try {
            return \WHMCS\Database\Capsule::schema()->hasTable($table);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Quick Pay: live/uncertain links, payments mid-processing, payments awaiting review. */
    public static function quickPay(): array
    {
        $out = array('live_links' => 0, 'processing' => 0, 'review' => 0);
        $db = \WHMCS\Database\Capsule::class;
        if (self::has('mod_md_quickpay_links')) {
            $out['live_links'] = (int) $db::table('mod_md_quickpay_links')->where(function ($q) {
                $q->whereIn('status', array('creating', 'created', 'uncertain', 'cancel_pending', 'partially_paid'))
                    ->orWhere('recon_status', 'orphan_watch');
            })->count();
        }
        if (self::has('mod_md_quickpay_payments')) {
            $out['processing'] = (int) $db::table('mod_md_quickpay_payments')->where('state', 'processing')->count();
            $out['review'] = (int) $db::table('mod_md_quickpay_payments')->where('state', 'needs_review')->count();
        }
        return $out;
    }

    /** Pause Reminders: services whose native override may still be module-applied; open claims; paused invoices. */
    public static function pauseReminders(): array
    {
        $out = array('unresolved_services' => 0, 'open_claims' => 0, 'paused_invoices' => 0);
        $db = \WHMCS\Database\Capsule::class;
        if (self::has('mod_md_pause_service_state')) {
            $out['unresolved_services'] = (int) $db::table('mod_md_pause_service_state')
                ->whereIn('restoration_status', array('applying', 'protected', 'restoring', 'error', 'conflict'))->count();
        }
        if (self::has('mod_md_pause_reminder_services')) {
            $out['open_claims'] = (int) $db::table('mod_md_pause_reminder_services')->whereIn('protection_status', array('active', 'pending'))->count();
        }
        if (self::has('mod_md_pause_reminders')) {
            $out['paused_invoices'] = (int) $db::table('mod_md_pause_reminders')->where('reminders_paused', 1)->count();
        }
        return $out;
    }

    /** @return int blocking total for a feature (paused invoices are informational only) */
    public static function blocking(string $feature): int
    {
        if ($feature === 'quick_pay') {
            return array_sum(self::quickPay());
        }
        $p = self::pauseReminders();
        return $p['unresolved_services'] + $p['open_claims'];
    }
}