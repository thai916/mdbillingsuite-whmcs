<?php
/**
 * Fake WHMCS gateway with failure injection for the unit tests.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use MdBillingSuite\PauseReminders\GatewayInterface;

class FakeGateway implements GatewayInterface
{
    public $invoices = array();
    public $services = array();
    public $clients = array();
    public $adminNames = array(1 => 'admin');
    public $settings = array();
    public $activity = array();
    public $emails = array();
    public $overrideWrites = array();
    public $dueDateWrites = array();

    /**
     * fn(int $serviceId, bool $enabled, string $date, FakeGateway $gw): string
     * Return one of: ok | fail | noop | garble | throw  (default ok).
     */
    public $overrideBehaviour = null;
    /** fn(): void called inside setServiceOverride before it takes effect (concurrency simulation). */
    public $duringOverride = null;

    /** ok | fail | noop (reports success but changes nothing) */
    public $dueDateBehaviour = 'ok';
    public $failEmail = false;

    public function getInvoice(int $invoiceId): ?array
    {
        return isset($this->invoices[$invoiceId]) ? $this->invoices[$invoiceId] : null;
    }

    public function setInvoiceDueDate(int $invoiceId, string $date): array
    {
        $this->dueDateWrites[] = array($invoiceId, $date);
        if ($this->dueDateBehaviour === 'fail') {
            return array('ok' => false, 'error' => 'simulated API failure');
        }
        if ($this->dueDateBehaviour === 'noop') {
            return array('ok' => true, 'error' => '');
        }
        $this->invoices[$invoiceId]['duedate'] = $date;
        return array('ok' => true, 'error' => '');
    }

    public function readInvoiceDueDate(int $invoiceId): ?string
    {
        return isset($this->invoices[$invoiceId]) ? substr($this->invoices[$invoiceId]['duedate'], 0, 10) : null;
    }

    public function getService(int $serviceId): ?array
    {
        return isset($this->services[$serviceId]) ? $this->services[$serviceId] : null;
    }

    public function setServiceOverride(int $serviceId, bool $enabled, string $date): array
    {
        $this->overrideWrites[] = array($serviceId, $enabled, $date);
        if ($this->duringOverride !== null) {
            call_user_func($this->duringOverride);
        }
        $mode = $this->overrideBehaviour === null
            ? 'ok'
            : call_user_func($this->overrideBehaviour, $serviceId, $enabled, $date, $this);
        if ($mode === 'throw') {
            throw new \RuntimeException('simulated exception');
        }
        if ($mode === 'fail') {
            return array('ok' => false, 'error' => 'simulated API failure');
        }
        if ($mode === 'noop') {
            return array('ok' => true, 'error' => '');
        }
        if ($mode === 'garble') {
            $this->services[$serviceId]['overideautosuspend'] = 1;
            $this->services[$serviceId]['overidesuspenduntil'] = '1970-01-01';
            return array('ok' => true, 'error' => '');
        }
        $this->services[$serviceId]['overideautosuspend'] = $enabled ? 1 : 0;
        $this->services[$serviceId]['overidesuspenduntil'] = $date;
        return array('ok' => true, 'error' => '');
    }

    public function sendInvoiceReminder(int $invoiceId): array
    {
        if ($this->failEmail) {
            return array('ok' => false, 'error' => 'SMTP unavailable');
        }
        $this->emails[] = $invoiceId;
        return array('ok' => true, 'error' => '');
    }

    public function getClients(array $clientIds): array
    {
        $out = array();
        foreach ($clientIds as $id) {
            if (isset($this->clients[$id])) {
                $out[$id] = $this->clients[$id];
            }
        }
        return $out;
    }

    public function getAdminNames(array $adminIds): array
    {
        $out = array();
        foreach ($adminIds as $id) {
            if (isset($this->adminNames[$id])) {
                $out[$id] = $this->adminNames[$id];
            }
        }
        return $out;
    }

    public function getAutomationSettings(): array
    {
        return $this->settings;
    }

    public function logActivity(string $message): void
    {
        $this->activity[] = $message;
    }

    /** Test helper: the native override as WHMCS would store it. */
    public function override(int $serviceId): array
    {
        return array(
            'status' => (int) $this->services[$serviceId]['overideautosuspend'],
            'date' => $this->services[$serviceId]['overidesuspenduntil'],
        );
    }
}
