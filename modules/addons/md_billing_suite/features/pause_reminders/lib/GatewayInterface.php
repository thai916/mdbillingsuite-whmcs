<?php
/**
 * MD Pause Reminders - contract for everything that touches WHMCS itself.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

interface GatewayInterface
{
    /**
     * Normalised invoice or null when it does not exist.
     * Keys: id, userid, number, status, total, balance, paid, duedate,
     *       items => list of [id, type, relid, description]
     */
    public function getInvoice(int $invoiceId): ?array;

    /** Update the due date through the documented UpdateInvoice API. */
    public function setInvoiceDueDate(int $invoiceId, string $date): array;

    /** Read the stored due date straight from the database (no cache). */
    public function readInvoiceDueDate(int $invoiceId): ?string;

    /**
     * Normalised hosting service or null.
     * Keys: id, userid, domain, domainstatus, nextduedate, productname,
     *       overideautosuspend, overidesuspenduntil
     */
    public function getService(int $serviceId): ?array;

    /**
     * Set the native Override Auto-Suspend through UpdateClientProduct.
     * Returns ['ok' => bool, 'error' => string]. Callers must verify by re-reading.
     */
    public function setServiceOverride(int $serviceId, bool $enabled, string $date): array;

    /** Send the standard invoice payment reminder through SendEmail. */
    public function sendInvoiceReminder(int $invoiceId): array;

    /** id => [name, currency_code, currency_prefix, currency_suffix] */
    public function getClients(array $clientIds): array;

    /** adminId => username (for display only). */
    public function getAdminNames(array $adminIds): array;

    /** Read-only copy of the WHMCS suspension/termination settings (may be empty). */
    public function getAutomationSettings(): array;

    public function logActivity(string $message): void;
}
