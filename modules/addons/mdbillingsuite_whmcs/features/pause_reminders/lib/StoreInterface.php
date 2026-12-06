<?php
/**
 * MD Pause Reminders - persistence contract.
 *
 * The production implementation is CapsuleStore. Tests use an in-memory
 * implementation so business logic can be verified without WHMCS or a database.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

interface StoreInterface
{
    /** Run $fn atomically and return its result. Exceptions roll back. */
    public function transaction(callable $fn);

    /* Invoice-level records (mod_md_pause_reminders) */
    public function getRecord(int $invoiceId): ?array;

    /** Insert or update the record for an invoice. */
    public function saveRecord(int $invoiceId, array $fields): void;

    /** Atomically consume a one-time form nonce. True only for the first caller. */
    public function consumeNonce(int $invoiceId, string $nonce): bool;

    public function listRecords(?array $statuses = null): array;

    /* Invoice-to-service protection (mod_md_pause_reminder_services) */
    public function getProtection(int $invoiceId, int $serviceId): ?array;

    public function saveProtection(int $invoiceId, int $serviceId, array $fields): void;

    /** Compare-and-set on protection_status. True when a row changed. */
    public function casProtection(int $invoiceId, int $serviceId, array $fromStatuses, array $fields): bool;

    /** Filter keys: invoice_id, service_id, statuses (array). */
    public function listProtections(array $filter = array()): array;

    public function countProtections(int $serviceId, array $statuses): int;

    /* Original service state (mod_md_pause_service_state) */
    public function getState(int $serviceId, bool $forUpdate = false): ?array;

    /** False when a row for the service already exists. */
    public function insertState(int $serviceId, array $fields): bool;

    public function updateState(int $serviceId, array $fields): void;

    /** Compare-and-set on restoration_status. $fields must change the status. */
    public function casState(int $serviceId, array $fromStatuses, array $fields): bool;

    public function listStates(?array $statuses = null): array;

    /* Audit log (mod_md_pause_reminder_logs) */
    public function addLog(?int $invoiceId, ?int $serviceId, ?int $adminId, string $action, string $details): void;

    /** Filter keys: invoice_id, service_id. Newest first. */
    public function listLogs(array $filter, int $limit, int $offset): array;

    public function logExistsOn(?int $invoiceId, string $action, string $details, string $date): bool;
}
