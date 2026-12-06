<?php
/**
 * Guards against column-name typos between the code and Schema.php, since the
 * Capsule layer itself cannot be executed without WHMCS.
 *
 * Every column written to the in-memory store during realistic workflows must
 * exist in the matching table definition, and every table must have the
 * unique/primary keys the logic depends on.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

class SchemaConsistencyTest extends TestCase
{
    private function schemaColumns($constant)
    {
        $code = file_get_contents(MD_MODULE_DIR . '/lib/Schema.php');
        $start = strpos($code, 'hasTable(self::' . $constant . ')');
        $this->assertTrue($start !== false, 'table block for ' . $constant);
        $end = strpos($code, '});', $start);
        $block = substr($code, $start, $end - $start);
        preg_match_all('/\$table->(?:increments|unsignedInteger|string|tinyInteger|date|dateTime|text)\(\'([a-z_]+)\'/', $block, $m);
        return array_unique($m[1]);
    }

    private function workflowStore()
    {
        $f = new Fixture();
        $f->hostedInvoice(1, 10);
        $f->hostedInvoice(2, 10);
        $f->invoice(3);
        $f->pause(1, array(10));
        $f->pause(2, array(10));
        $f->pause(3);
        $nonce = $f->rm->issueNonce(1);
        $f->gw->failEmail = true;
        $f->rm->resume(1, 1, array('due_date' => '2026-12-11', 'send_email' => true, 'hosting_mode' => 'date', 'hosting_date' => '2026-12-18', 'nonce' => $nonce));
        $f->rm->flagForReview(3, 'check me');
        $f->gw->services[10]['overidesuspenduntil'] = '2030-01-01';
        $f->rm->cleanupInvoice(2, 'paid');     // conflict path writes details
        $f->rm->cleanupInvoice(1, 'paid');
        $f->rm->reconcile();
        $f->audit->eventOncePerDay(3, 'reminder_suppressed', 'Invoice Payment Reminder');
        return $f->store;
    }

    private function keysOf(array $rows)
    {
        $keys = array();
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                $keys[$key] = true;
            }
        }
        return array_keys($keys);
    }

    public function testEveryRecordColumnWrittenExistsInTheSchema()
    {
        $store = $this->workflowStore();
        $columns = $this->schemaColumns('T_RECORDS');
        $this->assertTrue(count($store->records) >= 3);
        foreach ($this->keysOf($store->records) as $key) {
            $this->assertTrue(in_array($key, $columns, true), 'mod_md_pause_reminders.' . $key . ' is missing from the schema');
        }
        foreach (array('invoice_id', 'client_id', 'status', 'reminders_paused', 'resume_nonce', 'needs_review') as $required) {
            $this->assertTrue(in_array($required, $columns, true), $required);
        }
    }

    public function testEveryProtectionColumnWrittenExistsInTheSchema()
    {
        $store = $this->workflowStore();
        $columns = $this->schemaColumns('T_SERVICES');
        $this->assertTrue(count($store->claims) >= 2);
        foreach ($this->keysOf($store->claims) as $key) {
            $this->assertTrue(in_array($key, $columns, true), 'mod_md_pause_reminder_services.' . $key . ' is missing from the schema');
        }
    }

    public function testEveryStateColumnWrittenExistsInTheSchema()
    {
        $store = $this->workflowStore();
        $columns = $this->schemaColumns('T_STATE');
        $this->assertTrue(count($store->states) >= 1);
        foreach ($this->keysOf($store->states) as $key) {
            $this->assertTrue(in_array($key, $columns, true), 'mod_md_pause_service_state.' . $key . ' is missing from the schema');
        }
        $this->assertContains('details', $columns);
    }

    public function testEveryLogColumnWrittenExistsInTheSchema()
    {
        $store = $this->workflowStore();
        $columns = $this->schemaColumns('T_LOGS');
        $this->assertTrue(count($store->logs) >= 5);
        foreach ($this->keysOf($store->logs) as $key) {
            if ($key === 'admin_username') {
                continue; // joined from tbladmins at read time
            }
            $this->assertTrue(in_array($key, $columns, true), 'mod_md_pause_reminder_logs.' . $key . ' is missing from the schema');
        }
    }

    public function testUniqueKeysTheLogicDependsOnAreDefined()
    {
        $code = file_get_contents(MD_MODULE_DIR . '/lib/Schema.php');
        $this->assertContains("unsignedInteger('invoice_id')->unique()", $code);
        $this->assertContains("unique(array('invoice_id', 'service_id')", $code);
        $this->assertContains("unsignedInteger('service_id')->primary()", $code);
        $this->assertContains("engine = 'InnoDB'", $code);
        $this->assertContains("string('original_override_date', 10)", $code, 'zero dates must be stored as text, not DATE');
    }

    public function testStoreInterfaceIsFullyImplementedByBothStores()
    {
        require_once MD_MODULE_DIR . '/lib/Schema.php';
        require_once MD_MODULE_DIR . '/lib/CapsuleStore.php';
        $interface = new ReflectionClass('MdBillingSuite\\PauseReminders\\StoreInterface');
        foreach (array('ArrayStore', 'MdBillingSuite\\PauseReminders\\CapsuleStore') as $class) {
            $reflection = new ReflectionClass($class);
            foreach ($interface->getMethods() as $method) {
                $this->assertTrue($reflection->hasMethod($method->getName()), $class . '::' . $method->getName());
                $implemented = $reflection->getMethod($method->getName());
                $this->assertSame(
                    $method->getNumberOfParameters(),
                    $implemented->getNumberOfParameters(),
                    $class . '::' . $method->getName() . ' parameter count'
                );
            }
        }
    }

    public function testGatewayInterfaceIsFullyImplementedByBothGateways()
    {
        require_once MD_MODULE_DIR . '/lib/WhmcsGateway.php';
        $interface = new ReflectionClass('MdBillingSuite\\PauseReminders\\GatewayInterface');
        foreach (array('FakeGateway', 'MdBillingSuite\\PauseReminders\\WhmcsGateway') as $class) {
            $reflection = new ReflectionClass($class);
            foreach ($interface->getMethods() as $method) {
                $this->assertTrue($reflection->hasMethod($method->getName()), $class . '::' . $method->getName());
            }
        }
    }
}
