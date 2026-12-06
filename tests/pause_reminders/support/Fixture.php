<?php
/**
 * Wires the real managers to the in-memory store and the fake gateway.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use MdBillingSuite\PauseReminders\AuditLogger;
use MdBillingSuite\PauseReminders\HostingProtectionManager;
use MdBillingSuite\PauseReminders\ReminderManager;
use MdBillingSuite\PauseReminders\Support;

class Fixture
{
    public $store;
    public $gw;
    public $audit;
    public $hosting;
    public $rm;

    public function __construct($hostingEnabled = true)
    {
        Support::setNow('2026-12-04 10:00:00');
        $this->store = new ArrayStore();
        $this->gw = new FakeGateway();
        $this->audit = new AuditLogger($this->store, $this->gw);
        $this->hosting = new HostingProtectionManager($this->store, $this->gw, $this->audit);
        $this->rm = new ReminderManager($this->store, $this->gw, $this->hosting, $this->audit, (bool) $hostingEnabled);
        $this->gw->clients[1] = array('name' => 'Client One', 'currency_code' => 'INR', 'currency_prefix' => 'Rs ', 'currency_suffix' => '');
        $this->gw->clients[2] = array('name' => 'Client Two', 'currency_code' => 'USD', 'currency_prefix' => '$', 'currency_suffix' => '');
    }

    public function invoice($id, $userId = 1, $status = 'Unpaid', $total = 50000.0, $balance = 25000.0, $due = '2026-12-01', array $items = array())
    {
        $this->gw->invoices[$id] = array(
            'id' => $id, 'userid' => $userId, 'number' => (string) $id, 'status' => $status,
            'total' => (float) $total, 'balance' => (float) $balance, 'paid' => (float) ($total - $balance),
            'duedate' => $due, 'items' => $items,
        );
        return $id;
    }

    public function item($type, $relid, $id = 0)
    {
        return array('id' => $id ?: mt_rand(1000, 9999), 'type' => $type, 'relid' => $relid, 'description' => $type . ' item');
    }

    public function service($id, $userId = 1, $status = 'Active', $overrideStatus = 0, $until = '0000-00-00', $domain = null)
    {
        $this->gw->services[$id] = array(
            'id' => $id, 'userid' => $userId, 'domain' => $domain === null ? 'site' . $id . '.example' : $domain,
            'domainstatus' => $status, 'nextduedate' => '2026-12-20', 'productname' => 'Hosting Plan',
            'overideautosuspend' => $overrideStatus, 'overidesuspenduntil' => $until,
        );
        return $id;
    }

    /** Invoice with one hosting item and the service behind it. */
    public function hostedInvoice($invoiceId, $serviceId, $userId = 1, $overrideStatus = 0, $until = '0000-00-00')
    {
        $this->service($serviceId, $userId, 'Active', $overrideStatus, $until);
        return $this->invoice($invoiceId, $userId, 'Unpaid', 50000.0, 25000.0, '2026-12-01', array(
            $this->item('Hosting', $serviceId, $invoiceId * 10 + 1),
            $this->item('Item', 0, $invoiceId * 10 + 2),
        ));
    }

    /** Pause an invoice and protect the given services (hosting enabled). */
    public function pause($invoiceId, array $services = array(), $admin = 1, $reason = 'Project in progress')
    {
        $input = array('pause' => true, 'reason' => $reason);
        if (!empty($services)) {
            $input['hosting'] = true;
            $input['hosting_form'] = true;
            $input['services'] = $services;
        }
        return $this->rm->savePause($invoiceId, $admin, $input);
    }

    public function advance($seconds)
    {
        $t = strtotime(Support::now()) + $seconds;
        Support::setNow(date('Y-m-d H:i:s', $t));
    }
}
