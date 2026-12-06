<?php
/**
 * MD Pause Reminders - production persistence using WHMCS Capsule.
 *
 * Note on compare-and-set updates: MySQL reports "changed" rows, so every CAS
 * in this module moves a row to a *different* status value.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class CapsuleStore implements StoreInterface
{
    public function transaction(callable $fn)
    {
        return Capsule::connection()->transaction($fn);
    }

    private static function arr($row): ?array
    {
        return $row === null ? null : (array) $row;
    }

    /* ----------------------------- records ----------------------------- */

    public function getRecord(int $invoiceId): ?array
    {
        return self::arr(Capsule::table(Schema::T_RECORDS)->where('invoice_id', $invoiceId)->first());
    }

    public function saveRecord(int $invoiceId, array $fields): void
    {
        $now = Support::now();
        $fields['updated_at'] = $now;
        $query = Capsule::table(Schema::T_RECORDS)->where('invoice_id', $invoiceId);
        if ($query->exists()) {
            $query->update($fields);
            return;
        }
        $fields['invoice_id'] = $invoiceId;
        $fields['created_at'] = $now;
        if (!isset($fields['client_id'])) {
            $fields['client_id'] = 0;
        }
        try {
            Capsule::table(Schema::T_RECORDS)->insert($fields);
        } catch (\Exception $e) {
            // Lost an insert race on the unique invoice_id: update instead.
            unset($fields['invoice_id'], $fields['created_at']);
            Capsule::table(Schema::T_RECORDS)->where('invoice_id', $invoiceId)->update($fields);
        }
    }

    public function consumeNonce(int $invoiceId, string $nonce): bool
    {
        if ($nonce === '') {
            return false;
        }
        $changed = Capsule::table(Schema::T_RECORDS)
            ->where('invoice_id', $invoiceId)
            ->where('resume_nonce', $nonce)
            ->update(array('resume_nonce' => null, 'updated_at' => Support::now()));
        return $changed > 0;
    }

    public function listRecords(?array $statuses = null): array
    {
        $query = Capsule::table(Schema::T_RECORDS)->orderBy('id');
        if ($statuses !== null) {
            $query->whereIn('status', $statuses);
        }
        return array_map(array(__CLASS__, 'arr'), $query->get()->all());
    }

    /* --------------------------- protections --------------------------- */

    public function getProtection(int $invoiceId, int $serviceId): ?array
    {
        return self::arr(Capsule::table(Schema::T_SERVICES)
            ->where('invoice_id', $invoiceId)->where('service_id', $serviceId)->first());
    }

    public function saveProtection(int $invoiceId, int $serviceId, array $fields): void
    {
        $now = Support::now();
        $fields['updated_at'] = $now;
        $query = Capsule::table(Schema::T_SERVICES)
            ->where('invoice_id', $invoiceId)->where('service_id', $serviceId);
        if ($query->exists()) {
            $query->update($fields);
            return;
        }
        $fields['invoice_id'] = $invoiceId;
        $fields['service_id'] = $serviceId;
        $fields['created_at'] = $now;
        try {
            Capsule::table(Schema::T_SERVICES)->insert($fields);
        } catch (\Exception $e) {
            unset($fields['invoice_id'], $fields['service_id'], $fields['created_at']);
            Capsule::table(Schema::T_SERVICES)
                ->where('invoice_id', $invoiceId)->where('service_id', $serviceId)->update($fields);
        }
    }

    public function casProtection(int $invoiceId, int $serviceId, array $fromStatuses, array $fields): bool
    {
        $fields['updated_at'] = Support::now();
        $changed = Capsule::table(Schema::T_SERVICES)
            ->where('invoice_id', $invoiceId)->where('service_id', $serviceId)
            ->whereIn('protection_status', $fromStatuses)
            ->update($fields);
        return $changed > 0;
    }

    public function listProtections(array $filter = array()): array
    {
        $query = Capsule::table(Schema::T_SERVICES)->orderBy('id');
        if (isset($filter['invoice_id'])) {
            $query->where('invoice_id', (int) $filter['invoice_id']);
        }
        if (isset($filter['service_id'])) {
            $query->where('service_id', (int) $filter['service_id']);
        }
        if (isset($filter['statuses'])) {
            $query->whereIn('protection_status', $filter['statuses']);
        }
        return array_map(array(__CLASS__, 'arr'), $query->get()->all());
    }

    public function countProtections(int $serviceId, array $statuses): int
    {
        return (int) Capsule::table(Schema::T_SERVICES)
            ->where('service_id', $serviceId)
            ->whereIn('protection_status', $statuses)
            ->count();
    }

    /* ------------------------------ state ------------------------------ */

    public function getState(int $serviceId, bool $forUpdate = false): ?array
    {
        $query = Capsule::table(Schema::T_STATE)->where('service_id', $serviceId);
        if ($forUpdate) {
            $query->lockForUpdate();
        }
        return self::arr($query->first());
    }

    public function insertState(int $serviceId, array $fields): bool
    {
        $now = Support::now();
        $fields['service_id'] = $serviceId;
        $fields['created_at'] = $now;
        $fields['updated_at'] = $now;
        try {
            Capsule::table(Schema::T_STATE)->insert($fields);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function updateState(int $serviceId, array $fields): void
    {
        $fields['updated_at'] = Support::now();
        Capsule::table(Schema::T_STATE)->where('service_id', $serviceId)->update($fields);
    }

    public function casState(int $serviceId, array $fromStatuses, array $fields): bool
    {
        $fields['updated_at'] = Support::now();
        $changed = Capsule::table(Schema::T_STATE)
            ->where('service_id', $serviceId)
            ->whereIn('restoration_status', $fromStatuses)
            ->update($fields);
        return $changed > 0;
    }

    public function listStates(?array $statuses = null): array
    {
        $query = Capsule::table(Schema::T_STATE)->orderBy('service_id');
        if ($statuses !== null) {
            $query->whereIn('restoration_status', $statuses);
        }
        return array_map(array(__CLASS__, 'arr'), $query->get()->all());
    }

    /* ------------------------------- logs ------------------------------ */

    public function addLog(?int $invoiceId, ?int $serviceId, ?int $adminId, string $action, string $details): void
    {
        Capsule::table(Schema::T_LOGS)->insert(array(
            'invoice_id' => $invoiceId,
            'service_id' => $serviceId,
            'admin_id' => $adminId,
            'action' => Support::truncate($action, 40),
            'details' => Support::truncate($details, 2000),
            'created_at' => Support::now(),
        ));
    }

    public function listLogs(array $filter, int $limit, int $offset): array
    {
        $query = Capsule::table(Schema::T_LOGS . ' as l')
            ->leftJoin('tbladmins as a', 'a.id', '=', 'l.admin_id')
            ->orderBy('l.id', 'desc')
            ->select('l.*', 'a.username as admin_username');
        if (isset($filter['invoice_id'])) {
            $query->where('l.invoice_id', (int) $filter['invoice_id']);
        }
        if (isset($filter['service_id'])) {
            $query->where('l.service_id', (int) $filter['service_id']);
        }
        return array_map(array(__CLASS__, 'arr'), $query->skip($offset)->take($limit)->get()->all());
    }

    public function logExistsOn(?int $invoiceId, string $action, string $details, string $date): bool
    {
        $query = Capsule::table(Schema::T_LOGS)
            ->where('action', $action)
            ->where('details', $details)
            ->where('created_at', '>=', $date . ' 00:00:00')
            ->where('created_at', '<=', $date . ' 23:59:59');
        if ($invoiceId !== null) {
            $query->where('invoice_id', $invoiceId);
        }
        return $query->exists();
    }
}
