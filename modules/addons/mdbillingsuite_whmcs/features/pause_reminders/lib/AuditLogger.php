<?php
/**
 * MD Pause Reminders - audit trail.
 *
 * Every event is written to the module log table. Significant administrative
 * actions are additionally written to the native WHMCS Activity Log.
 * Logging must never break the operation being logged.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class AuditLogger
{
    private $store;
    private $gateway;

    public function __construct(StoreInterface $store, GatewayInterface $gateway)
    {
        $this->store = $store;
        $this->gateway = $gateway;
    }

    /** Module-history entry only. */
    public function event(?int $invoiceId, ?int $serviceId, ?int $adminId, string $action, string $details = ''): void
    {
        try {
            $this->store->addLog($invoiceId, $serviceId, $adminId, $action, $details);
        } catch (\Throwable $e) {
            // Never let logging failures break billing operations.
        }
    }

    /** Module-history entry plus a native WHMCS Activity Log line. */
    public function significant(?int $invoiceId, ?int $serviceId, ?int $adminId, string $action, string $details = ''): void
    {
        $this->event($invoiceId, $serviceId, $adminId, $action, $details);
        try {
            $parts = array($action);
            if ($invoiceId !== null) {
                $parts[] = 'Invoice #' . $invoiceId;
            }
            if ($serviceId !== null) {
                $parts[] = 'Service ID ' . $serviceId;
            }
            if ($details !== '') {
                $parts[] = Support::truncate($details, 200);
            }
            $this->gateway->logActivity(implode(' - ', $parts));
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /** Log once per day for identical (invoice, action, details) to avoid cron noise. */
    public function eventOncePerDay(?int $invoiceId, string $action, string $details): void
    {
        try {
            if ($this->store->logExistsOn($invoiceId, $action, $details, Support::today())) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }
        $this->event($invoiceId, null, null, $action, $details);
    }
}
