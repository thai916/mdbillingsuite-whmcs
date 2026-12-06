<?php
/**
 * In-memory StoreInterface used by the unit tests.
 *
 * It mirrors the behaviour the production CapsuleStore relies on, including
 * MySQL "changed rows" semantics for compare-and-set updates and rollback of
 * a failed transaction.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use MdBillingSuite\PauseReminders\StoreInterface;
use MdBillingSuite\PauseReminders\Support;

class ArrayStore implements StoreInterface
{
    public $records = array();
    public $claims = array();
    public $states = array();
    public $logs = array();
    private $seq = 0;

    /** @var callable|null fn(array $fields): bool - throw on saveRecord when true */
    public $failSaveRecordWhen = null;

    private static $recordDefaults = array(
        'client_id' => 0, 'status' => 'paused', 'reminders_paused' => 0, 'original_due_date' => null,
        'resumed_due_date' => null, 'reason' => null, 'paused_at' => null, 'paused_by' => null,
        'resumed_at' => null, 'resumed_by' => null, 'completed_at' => null, 'completed_reason' => null,
        'hosting_release_mode' => null, 'hosting_release_date' => null, 'email_status' => null,
        'email_error' => null, 'email_attempted_at' => null, 'resume_nonce' => null,
        'needs_review' => 0, 'review_note' => null, 'created_at' => null, 'updated_at' => null,
    );
    private static $claimDefaults = array(
        'protection_status' => 'pending', 'protected_at' => null, 'protected_by' => null,
        'released_at' => null, 'released_by' => null, 'release_reason' => null, 'last_error' => null,
        'created_at' => null, 'updated_at' => null,
    );
    private static $stateDefaults = array(
        'original_override_status' => 0, 'original_override_date' => '0000-00-00',
        'module_applied_override_status' => 1, 'module_applied_override_date' => '0000-00-00',
        'restoration_status' => 'applying', 'details' => null, 'created_at' => null, 'updated_at' => null,
    );

    public function transaction(callable $fn)
    {
        $snapshot = array($this->records, $this->claims, $this->states, $this->logs);
        try {
            return $fn();
        } catch (\Throwable $e) {
            list($this->records, $this->claims, $this->states, $this->logs) = $snapshot;
            throw $e;
        }
    }

    /** MySQL only counts rows whose values actually changed. */
    private static function changed(array $row, array $fields): bool
    {
        foreach ($fields as $key => $value) {
            if ($key === 'updated_at') {
                continue;
            }
            if (!array_key_exists($key, $row) || $row[$key] !== $value) {
                return true;
            }
        }
        return false;
    }

    /* records */
    public function getRecord(int $invoiceId): ?array
    {
        return isset($this->records[$invoiceId]) ? $this->records[$invoiceId] : null;
    }

    public function saveRecord(int $invoiceId, array $fields): void
    {
        if ($this->failSaveRecordWhen !== null && call_user_func($this->failSaveRecordWhen, $fields)) {
            throw new \RuntimeException('simulated database failure');
        }
        $now = Support::now();
        if (!isset($this->records[$invoiceId])) {
            $this->records[$invoiceId] = array_merge(self::$recordDefaults, array(
                'id' => ++$this->seq, 'invoice_id' => $invoiceId, 'created_at' => $now,
            ));
        }
        $this->records[$invoiceId] = array_merge($this->records[$invoiceId], $fields, array('updated_at' => $now));
    }

    public function consumeNonce(int $invoiceId, string $nonce): bool
    {
        if ($nonce === '' || !isset($this->records[$invoiceId]) || $this->records[$invoiceId]['resume_nonce'] !== $nonce) {
            return false;
        }
        $this->records[$invoiceId]['resume_nonce'] = null;
        return true;
    }

    public function listRecords(?array $statuses = null): array
    {
        $out = array();
        foreach ($this->records as $row) {
            if ($statuses === null || in_array($row['status'], $statuses, true)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /* claims */
    private static function key(int $invoiceId, int $serviceId): string
    {
        return $invoiceId . ':' . $serviceId;
    }

    public function getProtection(int $invoiceId, int $serviceId): ?array
    {
        $key = self::key($invoiceId, $serviceId);
        return isset($this->claims[$key]) ? $this->claims[$key] : null;
    }

    public function saveProtection(int $invoiceId, int $serviceId, array $fields): void
    {
        $key = self::key($invoiceId, $serviceId);
        $now = Support::now();
        if (!isset($this->claims[$key])) {
            $this->claims[$key] = array_merge(self::$claimDefaults, array(
                'id' => ++$this->seq, 'invoice_id' => $invoiceId, 'service_id' => $serviceId, 'created_at' => $now,
            ));
        }
        $this->claims[$key] = array_merge($this->claims[$key], $fields, array('updated_at' => $now));
    }

    public function casProtection(int $invoiceId, int $serviceId, array $fromStatuses, array $fields): bool
    {
        $key = self::key($invoiceId, $serviceId);
        if (!isset($this->claims[$key]) || !in_array($this->claims[$key]['protection_status'], $fromStatuses, true)) {
            return false;
        }
        if (!self::changed($this->claims[$key], $fields)) {
            return false;
        }
        $this->claims[$key] = array_merge($this->claims[$key], $fields, array('updated_at' => Support::now()));
        return true;
    }

    public function listProtections(array $filter = array()): array
    {
        $out = array();
        foreach ($this->claims as $row) {
            if (isset($filter['invoice_id']) && (int) $row['invoice_id'] !== (int) $filter['invoice_id']) {
                continue;
            }
            if (isset($filter['service_id']) && (int) $row['service_id'] !== (int) $filter['service_id']) {
                continue;
            }
            if (isset($filter['statuses']) && !in_array($row['protection_status'], $filter['statuses'], true)) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    public function countProtections(int $serviceId, array $statuses): int
    {
        return count($this->listProtections(array('service_id' => $serviceId, 'statuses' => $statuses)));
    }

    /* state */
    public function getState(int $serviceId, bool $forUpdate = false): ?array
    {
        return isset($this->states[$serviceId]) ? $this->states[$serviceId] : null;
    }

    public function insertState(int $serviceId, array $fields): bool
    {
        if (isset($this->states[$serviceId])) {
            return false;
        }
        $now = Support::now();
        $this->states[$serviceId] = array_merge(self::$stateDefaults, $fields, array(
            'service_id' => $serviceId, 'created_at' => $now, 'updated_at' => $now,
        ));
        return true;
    }

    public function updateState(int $serviceId, array $fields): void
    {
        if (isset($this->states[$serviceId])) {
            $this->states[$serviceId] = array_merge($this->states[$serviceId], $fields, array('updated_at' => Support::now()));
        }
    }

    public function casState(int $serviceId, array $fromStatuses, array $fields): bool
    {
        if (!isset($this->states[$serviceId]) || !in_array($this->states[$serviceId]['restoration_status'], $fromStatuses, true)) {
            return false;
        }
        if (!self::changed($this->states[$serviceId], $fields)) {
            return false;
        }
        $this->states[$serviceId] = array_merge($this->states[$serviceId], $fields, array('updated_at' => Support::now()));
        return true;
    }

    public function listStates(?array $statuses = null): array
    {
        $out = array();
        foreach ($this->states as $row) {
            if ($statuses === null || in_array($row['restoration_status'], $statuses, true)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /* logs */
    public function addLog(?int $invoiceId, ?int $serviceId, ?int $adminId, string $action, string $details): void
    {
        $this->logs[] = array(
            'id' => ++$this->seq, 'invoice_id' => $invoiceId, 'service_id' => $serviceId, 'admin_id' => $adminId,
            'action' => $action, 'details' => $details, 'created_at' => Support::now(), 'admin_username' => null,
        );
    }

    public function listLogs(array $filter, int $limit, int $offset): array
    {
        $rows = array();
        foreach (array_reverse($this->logs) as $row) {
            if (isset($filter['invoice_id']) && (int) $row['invoice_id'] !== (int) $filter['invoice_id']) {
                continue;
            }
            if (isset($filter['service_id']) && (int) $row['service_id'] !== (int) $filter['service_id']) {
                continue;
            }
            $rows[] = $row;
        }
        return array_slice($rows, $offset, $limit);
    }

    public function logExistsOn(?int $invoiceId, string $action, string $details, string $date): bool
    {
        foreach ($this->logs as $row) {
            if ($row['action'] === $action && $row['details'] === $details && substr($row['created_at'], 0, 10) === $date
                && ($invoiceId === null || $row['invoice_id'] === $invoiceId)) {
                return true;
            }
        }
        return false;
    }

    /** Test helper: all log actions for an invoice/service. */
    public function actions(?int $invoiceId = null): array
    {
        $out = array();
        foreach ($this->logs as $row) {
            if ($invoiceId === null || $row['invoice_id'] === $invoiceId) {
                $out[] = $row['action'];
            }
        }
        return $out;
    }
}
