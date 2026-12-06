<?php
/**
 * MD Pause Reminders - adapter around documented WHMCS APIs.
 *
 * Writes go through localAPI() (UpdateInvoice, UpdateClientProduct, SendEmail).
 * Reads of invoice/service data use GetInvoice or read-only Capsule queries.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class WhmcsGateway implements GatewayInterface
{
    const REMINDER_TEMPLATE = 'Invoice Payment Reminder';

    private $invoiceCache = array();

    /* ----------------------------- invoices ---------------------------- */

    public function getInvoice(int $invoiceId): ?array
    {
        if ($invoiceId <= 0) {
            return null;
        }
        if (array_key_exists($invoiceId, $this->invoiceCache)) {
            return $this->invoiceCache[$invoiceId];
        }
        $result = localAPI('GetInvoice', array('invoiceid' => $invoiceId));
        if (!is_array($result) || !isset($result['result']) || $result['result'] !== 'success') {
            // Do not cache failures: the invoice may be created/changed later in the request.
            return null;
        }
        $items = array();
        $rawItems = array();
        if (isset($result['items']['item']) && is_array($result['items']['item'])) {
            $rawItems = $result['items']['item'];
            // A single item can be returned as an associative array.
            if (isset($rawItems['id'])) {
                $rawItems = array($rawItems);
            }
        } elseif (isset($result['items']) && is_array($result['items'])) {
            $rawItems = $result['items'];
        }
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = array(
                'id' => isset($item['id']) ? (int) $item['id'] : 0,
                'type' => isset($item['type']) ? (string) $item['type'] : '',
                'relid' => isset($item['relid']) ? (int) $item['relid'] : 0,
                'description' => isset($item['description']) ? (string) $item['description'] : '',
            );
        }
        $total = isset($result['total']) ? (float) $result['total'] : 0.0;
        $balance = isset($result['balance']) ? (float) $result['balance'] : 0.0;
        $invoice = array(
            'id' => $invoiceId,
            'userid' => isset($result['userid']) ? (int) $result['userid'] : 0,
            'number' => isset($result['invoicenum']) && $result['invoicenum'] !== '' ? (string) $result['invoicenum'] : (string) $invoiceId,
            'status' => isset($result['status']) ? (string) $result['status'] : '',
            'total' => $total,
            'balance' => $balance,
            'paid' => max(0.0, round($total - $balance, 2)),
            'duedate' => isset($result['duedate']) ? (string) $result['duedate'] : '',
            'items' => $items,
        );
        $this->invoiceCache[$invoiceId] = $invoice;
        return $invoice;
    }

    public function setInvoiceDueDate(int $invoiceId, string $date): array
    {
        unset($this->invoiceCache[$invoiceId]);
        try {
            $result = localAPI('UpdateInvoice', array('invoiceid' => $invoiceId, 'duedate' => $date));
        } catch (\Throwable $e) {
            return array('ok' => false, 'error' => $e->getMessage());
        }
        if (is_array($result) && isset($result['result']) && $result['result'] === 'success') {
            return array('ok' => true, 'error' => '');
        }
        return array('ok' => false, 'error' => is_array($result) && isset($result['message']) ? (string) $result['message'] : 'Unknown API error');
    }

    public function readInvoiceDueDate(int $invoiceId): ?string
    {
        $value = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('duedate');
        return $value === null ? null : substr((string) $value, 0, 10);
    }

    /* ----------------------------- services ---------------------------- */

    public function getService(int $serviceId): ?array
    {
        if ($serviceId <= 0) {
            return null;
        }
        $row = Capsule::table('tblhosting as h')
            ->leftJoin('tblproducts as p', 'p.id', '=', 'h.packageid')
            ->where('h.id', $serviceId)
            ->first(array(
                'h.id', 'h.userid', 'h.domain', 'h.domainstatus', 'h.nextduedate',
                'h.overideautosuspend', 'h.overidesuspenduntil', 'p.name as productname',
            ));
        if ($row === null) {
            return null;
        }
        $row = (array) $row;
        return array(
            'id' => (int) $row['id'],
            'userid' => (int) $row['userid'],
            'domain' => (string) $row['domain'],
            'domainstatus' => (string) $row['domainstatus'],
            'nextduedate' => $row['nextduedate'] === null ? '' : (string) $row['nextduedate'],
            'productname' => (string) $row['productname'],
            'overideautosuspend' => (int) $row['overideautosuspend'],
            'overidesuspenduntil' => $row['overidesuspenduntil'] === null ? null : (string) $row['overidesuspenduntil'],
        );
    }

    public function setServiceOverride(int $serviceId, bool $enabled, string $date): array
    {
        try {
            $result = localAPI('UpdateClientProduct', array(
                'serviceid' => $serviceId,
                // The API parameter spelling "overide" is intentional (WHMCS spelling).
                'overideautosuspend' => $enabled ? 'on' : 'off',
                'overidesuspenduntil' => $date,
            ));
        } catch (\Throwable $e) {
            return array('ok' => false, 'error' => $e->getMessage());
        }
        if (is_array($result) && isset($result['result']) && $result['result'] === 'success') {
            return array('ok' => true, 'error' => '');
        }
        return array('ok' => false, 'error' => is_array($result) && isset($result['message']) ? (string) $result['message'] : 'Unknown API error');
    }

    /* ------------------------------ email ------------------------------ */

    public function sendInvoiceReminder(int $invoiceId): array
    {
        try {
            $result = localAPI('SendEmail', array(
                'messagename' => self::REMINDER_TEMPLATE,
                'id' => $invoiceId,
            ));
        } catch (\Throwable $e) {
            return array('ok' => false, 'error' => $e->getMessage());
        }
        if (is_array($result) && isset($result['result']) && $result['result'] === 'success') {
            return array('ok' => true, 'error' => '');
        }
        return array('ok' => false, 'error' => is_array($result) && isset($result['message']) ? (string) $result['message'] : 'Unknown API error');
    }

    /* ------------------------------ misc ------------------------------- */

    public function getClients(array $clientIds): array
    {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        if (empty($clientIds)) {
            return array();
        }
        $out = array();
        $rows = Capsule::table('tblclients as c')
            ->leftJoin('tblcurrencies as cur', 'cur.id', '=', 'c.currency')
            ->whereIn('c.id', $clientIds)
            ->get(array('c.id', 'c.firstname', 'c.lastname', 'c.companyname', 'cur.code', 'cur.prefix', 'cur.suffix'));
        foreach ($rows as $row) {
            $row = (array) $row;
            $name = trim($row['firstname'] . ' ' . $row['lastname']);
            if ($row['companyname'] !== null && $row['companyname'] !== '') {
                $name .= ' (' . $row['companyname'] . ')';
            }
            $out[(int) $row['id']] = array(
                'name' => $name,
                'currency_code' => (string) $row['code'],
                'currency_prefix' => (string) $row['prefix'],
                'currency_suffix' => (string) $row['suffix'],
            );
        }
        return $out;
    }

    public function getAdminNames(array $adminIds): array
    {
        $adminIds = array_values(array_unique(array_filter(array_map('intval', $adminIds))));
        if (empty($adminIds)) {
            return array();
        }
        $out = array();
        foreach (Capsule::table('tbladmins')->whereIn('id', $adminIds)->get(array('id', 'username')) as $row) {
            $out[(int) $row->id] = (string) $row->username;
        }
        return $out;
    }

    public function getAutomationSettings(): array
    {
        try {
            $rows = Capsule::table('tblconfiguration')
                ->whereIn('setting', array('AutoSuspension', 'AutoSuspensionDays', 'AutoTermination', 'AutoTerminationDays'))
                ->pluck('value', 'setting');
            return is_object($rows) && method_exists($rows, 'all') ? $rows->all() : (array) $rows;
        } catch (\Throwable $e) {
            return array();
        }
    }

    public function logActivity(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('MD Pause Reminders: ' . $message);
        }
    }

    /* ------------------- admin session / module settings ---------------- */

    public static function currentAdminId(): int
    {
        return isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0;
    }

    /** Value of an addon configuration field from tbladdonmodules. */
    public static function moduleSetting(string $setting, $default = '')
    {
        try {
            $value = Capsule::table('tbladdonmodules')
                ->where('module', Support::MODULE)
                ->where('setting', $setting)
                ->value('value');
            return $value === null ? $default : $value;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * Server-side check that the admin's role is granted access to this addon
     * (Setup > Addon Modules > Access Control). Fails closed.
     */
    public static function adminHasAccess(int $adminId): bool
    {
        if ($adminId <= 0) {
            return false;
        }
        try {
            $roleId = (int) Capsule::table('tbladmins')->where('id', $adminId)->value('roleid');
            $access = (string) Capsule::table('tbladdonmodules')
                ->where('module', Support::MODULE)
                ->where('setting', 'access')
                ->value('value');
            if ($roleId <= 0 || $access === '') {
                return false;
            }
            return in_array((string) $roleId, array_map('trim', explode(',', $access)), true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function hostingProtectionEnabled(): bool
    {
        return self::moduleSetting('enable_hosting_protection', '') === 'on';
    }
}
