<?php
/**
 * MD Billing Suite - activation, deactivation and upgrade
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
final class Lifecycle
{
    /** Idempotent schema + secret provisioning for both features. Never drops anything. */
    private static function provision(): array
    {
        $notes = array();
        Kv::install();
        foreach (Features::ALL as $feature) {
            if (!Features::load($feature)) {
                throw new \RuntimeException(Features::LABELS[$feature] . ' could not be loaded: ' . Features::loadError($feature));
            }
        }
        \MdBillingSuite\PauseReminders\Schema::install();
        \MdBillingSuite\QuickPay\Schema::install();
        if (function_exists('encrypt') && function_exists('decrypt')) {
            // Never regenerated: keeps issued payment URLs and the configured Razorpay webhook valid.
            \MdBillingSuite\QuickPay\Secrets::ensure('token_secret');
            \MdBillingSuite\QuickPay\Secrets::ensure('webhook_secret');
        } else {
            $notes[] = 'WHMCS encrypt()/decrypt() unavailable: Quick Pay secrets were not created.';
        }
        foreach (Features::ALL as $feature) {
            if (Kv::get('state:' . $feature, '') === '') {
                Kv::set('state:' . $feature, 'disabled'); // clean install: nothing is enabled until an administrator decides
            }
        }
        Kv::set('schema_version', '1');
        Kv::set('installed_version', MDBS_VERSION);
        return $notes;
    }

    public static function activate(): array
    {
        try {
            Features::reset();
            foreach (Features::ALL as $feature) {
                $conflict = Legacy::conflict($feature);
                if ($conflict !== null) {
                    return array('status' => 'error', 'description' => 'Activation refused: ' . $conflict);
                }
            }
            $notes = self::provision();
            return array('status' => 'success', 'description' => 'MD Billing Suite for WHMCS activated. Both features are DISABLED for new operations until enabled under Addons > MD Billing Suite for WHMCS > Settings. '
                . implode(' ', $notes));
        } catch (\Throwable $e) {
            return array('status' => 'error', 'description' => 'Activation failed: ' . get_class($e) . ' - ' . $e->getMessage());
        }
    }

    /**
     * WHMCS may or may not honour an "error" result (verified on a live install in docs/TEST-RESULTS.md);
     * the Settings page offers the same checks as an explicit pre-flight.
     */
    public static function deactivate(): array
    {
        try {
            Features::reset();
            $qp = Obligations::quickPay();
            if (array_sum($qp) > 0) {
                return array('status' => 'error', 'description' => 'MD Billing Suite for WHMCS cannot be deactivated safely yet. Quick Pay: ' . $qp['live_links'] . ' live/uncertain link(s), '
                    . $qp['processing'] . ' payment(s) mid-processing, ' . $qp['review'] . ' payment(s) awaiting review. Set Quick Pay to "draining", use "Wind down" and '
                    . '"Run reconciliation now" on the Quick Pay page, resolve flagged payments, then deactivate. See docs/SAFE-SHUTDOWN.md.');
            }
            $pr = Obligations::pauseReminders();
            if ($pr['unresolved_services'] + $pr['open_claims'] > 0) {
                if (Features::load('pause_reminders')) {
                    $admin = Access::adminId();
                    $result = \MdBillingSuite\PauseReminders\Container::hosting()->prepareForDeactivation($admin > 0 ? $admin : null);
                    if (count($result['unresolved']) > 0) {
                        return array('status' => 'error', 'description' => 'MD Billing Suite for WHMCS cannot be deactivated: ' . count($result['unresolved'])
                            . ' hosting service(s) could not be restored safely. Resolve them under Pause Reminders > Hosting protection, then deactivate.');
                    }
                } else {
                    return array('status' => 'error', 'description' => 'Pause Reminders cannot be loaded to restore protected hosting services; deactivation refused.');
                }
            }
            $note = $pr['paused_invoices'] > 0 ? ' Note: ' . $pr['paused_invoices'] . ' invoice(s) still have reminders paused; their reminders will be sent normally again once the addon is inactive.' : '';
            return array('status' => 'success', 'description' => 'MD Billing Suite for WHMCS deactivated. History, ledgers and signing secrets are preserved.' . $note);
        } catch (\Throwable $e) {
            return array('status' => 'error', 'description' => 'Safety check failed, deactivation refused: ' . get_class($e));
        }
    }

    public static function upgrade(array $vars): void
    {
        Features::reset();
        self::provision();
    }
}
