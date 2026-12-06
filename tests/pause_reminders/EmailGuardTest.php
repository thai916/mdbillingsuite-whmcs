<?php
/**
 * EmailPreSend decision logic: only the exact reminder templates of a paused
 * invoice are aborted; everything else is untouched.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use MdBillingSuite\PauseReminders\EmailGuard;

class EmailGuardTest extends TestCase
{
    private $pausedInvoices;
    private $invoiceTemplates;
    private $lookups;

    protected function setUp()
    {
        $this->pausedInvoices = array(101 => true);
        $this->invoiceTemplates = array(
            'Invoice Payment Reminder', 'First Invoice Overdue Notice', 'Second Invoice Overdue Notice',
            'Third Invoice Overdue Notice', 'Invoice Created', 'Invoice Payment Confirmation',
            'Credit Card Payment Due', 'Custom Overdue Notice',
        );
        $this->lookups = array('template' => 0, 'paused' => 0);
    }

    private function decide($name, $relid, array $extra = array())
    {
        return EmailGuard::decide(
            $name,
            $relid,
            $extra,
            function ($template) {
                $this->lookups['template']++;
                return in_array($template, $this->invoiceTemplates, true);
            },
            function ($invoiceId) {
                $this->lookups['paused']++;
                return isset($this->pausedInvoices[$invoiceId]);
            }
        );
    }

    public function testAllFourReminderTemplatesAreSuppressedForAPausedInvoice()
    {
        foreach (\MdBillingSuite\PauseReminders\Support::builtInTemplates() as $name) {
            $this->assertTrue($this->decide($name, 101), $name);
        }
    }

    public function testOtherInvoicesAreNotSuppressed()
    {
        $this->assertFalse($this->decide('Invoice Payment Reminder', 102));
        $this->assertFalse($this->decide('First Invoice Overdue Notice', 5));
    }

    public function testUnrelatedEmailsAreNeverSuppressedEvenWithTheSameId()
    {
        foreach (array(
            'Invoice Created', 'Invoice Payment Confirmation', 'Invoice Payment Receipt',
            'Hosting Account Welcome Email', 'Domain Renewal Notice', 'Password Reset Validation',
            'Support Ticket Opened', 'Service Suspension Notification',
        ) as $name) {
            $this->assertFalse($this->decide($name, 101), $name);
        }
    }

    public function testNearMissNamesAreNotMatched()
    {
        $this->assertFalse($this->decide('invoice payment reminder', 101));
        $this->assertFalse($this->decide('Invoice Payment Reminder (copy)', 101));
        $this->assertFalse($this->decide(' Invoice Payment Reminder', 101));
    }

    public function testInvalidRelidIsIgnored()
    {
        $this->assertFalse($this->decide('Invoice Payment Reminder', 0));
        $this->assertFalse($this->decide('Invoice Payment Reminder', -5));
        $this->assertFalse($this->decide('Invoice Payment Reminder', ''));
        $this->assertFalse($this->decide('Invoice Payment Reminder', null));
    }

    public function testNonStringMessageNameIsIgnored()
    {
        $this->assertFalse($this->decide(null, 101));
        $this->assertFalse($this->decide(array('Invoice Payment Reminder'), 101));
    }

    public function testATemplateOfAnotherTypeWithTheSameNameIsNotSuppressed()
    {
        $this->invoiceTemplates = array(); // no template of type "invoice" with that name
        $this->assertFalse($this->decide('Invoice Payment Reminder', 101));
    }

    public function testExtraTemplatesRequireInvoiceTypeAndExactName()
    {
        $this->assertTrue($this->decide('Custom Overdue Notice', 101, array('Custom Overdue Notice')));
        $this->assertFalse($this->decide('Custom Overdue Notice', 101, array()));
        $this->invoiceTemplates = array('Invoice Payment Reminder');
        $this->assertFalse($this->decide('Custom Overdue Notice', 101, array('Custom Overdue Notice')));
        // A configured name that is not an invoice template (e.g. a general one) is ignored.
        $this->assertFalse($this->decide('Password Reset Validation', 101, array('Password Reset Validation')));
    }

    public function testNoDatabaseLookupsForUnrelatedEmails()
    {
        $this->decide('Hosting Account Welcome Email', 101);
        $this->decide('Invoice Created', 101);
        $this->assertSame(0, $this->lookups['template']);
        $this->assertSame(0, $this->lookups['paused']);
    }

    public function testMinimalLookupsForAReminder()
    {
        $this->decide('Invoice Payment Reminder', 101);
        $this->assertSame(1, $this->lookups['template']);
        $this->assertSame(1, $this->lookups['paused']);
    }

    public function testPauseLookupIsSkippedWhenTheTemplateIsNotAnInvoiceTemplate()
    {
        $this->invoiceTemplates = array();
        $this->decide('Invoice Payment Reminder', 101);
        $this->assertSame(0, $this->lookups['paused']);
    }
}
