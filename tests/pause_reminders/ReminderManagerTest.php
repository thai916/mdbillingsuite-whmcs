<?php
/**
 * Invoice workflows: pause, resume, email retry, cleanup and reconciliation.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use MdBillingSuite\PauseReminders\Support;

class ReminderManagerTest extends TestCase
{
    /** @var Fixture */
    private $f;

    protected function setUp()
    {
        $this->f = new Fixture();
    }

    private function resumeInput($invoiceId, array $override = array())
    {
        return array_merge(array(
            'due_date' => '2026-12-11',
            'send_email' => true,
            'hosting_mode' => 'date',
            'hosting_date' => '2026-12-18',
            'nonce' => $this->f->rm->issueNonce($invoiceId),
        ), $override);
    }

    private function record($invoiceId)
    {
        return $this->f->store->getRecord($invoiceId);
    }

    /* ---------------------------- pause ---------------------------- */

    public function testPausingAPartiallyPaidInvoiceLeavesBillingDataUntouched()
    {
        $this->f->invoice(1);
        $before = $this->f->gw->invoices[1];
        $r = $this->f->pause(1);
        $this->assertTrue($r['ok'], $r['message']);
        $rec = $this->record(1);
        $this->assertSame('paused', $rec['status']);
        $this->assertSame(1, $rec['reminders_paused']);
        $this->assertSame('2026-12-01', $rec['original_due_date']);
        $this->assertSame('Project in progress', $rec['reason']);
        $this->assertSame(1, $rec['paused_by']);
        $this->assertSame($before, $this->f->gw->invoices[1], 'status, total, balance and due date unchanged');
        $this->assertCount(0, $this->f->gw->dueDateWrites);
        $this->assertContains('reminders_paused', $this->f->store->actions(1));
        // WhmcsGateway::logActivity() adds the "MD Pause Reminders: " prefix in production.
        $this->assertContains('reminders_paused - Invoice #1 - Project in progress', $this->f->gw->activity);
    }

    public function testOnlyUnpaidInvoicesWithABalanceCanBePaused()
    {
        $this->f->invoice(2, 1, 'Paid', 100, 0);
        $this->f->invoice(3, 1, 'Cancelled', 100, 100);
        $this->f->invoice(4, 1, 'Refunded', 100, 0);
        $this->f->invoice(5, 1, 'Unpaid', 100, 0);
        foreach (array(2, 3, 4, 5) as $id) {
            $r = $this->f->pause($id);
            $this->assertFalse($r['ok'], "invoice $id");
            $this->assertSame('cannot_pause', $r['code']);
            $this->assertNull($this->record($id));
        }
        $this->assertSame('invoice_not_found', $this->f->pause(404)['code']);
    }

    public function testNothingIsSavedWithoutPauseOrHosting()
    {
        $this->f->invoice(1);
        $this->assertSame('nothing_to_save', $this->f->rm->savePause(1, 1, array('reason' => 'x'))['code']);
        $this->assertNull($this->record(1));
    }

    public function testEditingAPausedInvoiceUpdatesTheNotesOnly()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $pausedAt = $this->record(1)['paused_at'];
        $this->f->advance(3600);
        $r = $this->f->rm->savePause(1, 1, array('reason' => 'Waiting for content'));
        $this->assertTrue($r['ok']);
        $this->assertSame('Waiting for content', $this->record(1)['reason']);
        $this->assertSame($pausedAt, $this->record(1)['paused_at']);
        $this->assertSame('paused', $this->record(1)['status']);
    }

    /* ----------------------- eligible hosting ----------------------- */

    public function testOnlyVerifiedHostingItemsOfTheInvoiceClientAreEligible()
    {
        $f = $this->f;
        $f->service(10, 1, 'Active');
        $f->service(11, 2, 'Active');   // belongs to another client
        $f->service(12, 1, 'Suspended');
        $f->invoice(1, 1, 'Unpaid', 100, 100, '2026-12-01', array(
            $f->item('Hosting', 10, 1), $f->item('Hosting', 11, 2), $f->item('Hosting', 12, 3),
            $f->item('Hosting', 10, 4),          // duplicate reference
            $f->item('Hosting', 999, 5),         // unknown service
            $f->item('DomainRegister', 50, 6), $f->item('Domain', 50, 7), $f->item('DomainTransfer', 50, 8),
            $f->item('Addon', 10, 9), $f->item('PromoHosting', 10, 10), $f->item('Item', 0, 11),
        ));
        $rows = $f->rm->eligibleServices(1);
        $this->assertCount(2, $rows);
        $this->assertSame(10, $rows[0]['service_id']);
        $this->assertTrue($rows[0]['selectable']);
        $this->assertSame(12, $rows[1]['service_id']);
        $this->assertFalse($rows[1]['selectable']);
        $this->assertSame('service_status', $rows[1]['reason']);
        $this->assertSame(array(), $f->rm->eligibleServices(404));
    }

    public function testHostingProtectionIsOptionalAndDisabledByDefaultSetting()
    {
        $f = new Fixture(false);
        $f->hostedInvoice(1, 10);
        $r = $f->pause(1, array(10));
        $this->assertFalse($r['ok']);
        $this->assertSame('hosting_disabled', $r['code']);
        $this->assertNull($f->store->getRecord(1));
        $this->assertCount(0, $f->gw->overrideWrites);
        $this->assertTrue($f->pause(1)['ok'], 'reminder pause still works without hosting protection');
        $this->assertCount(0, $f->gw->overrideWrites);
    }

    public function testPausingDoesNotEnableHostingProtectionByItself()
    {
        $this->f->hostedInvoice(1, 10);
        $this->assertTrue($this->f->pause(1)['ok']);
        $this->assertCount(0, $this->f->gw->overrideWrites);
        $this->assertSame(0, $this->f->gw->override(10)['status']);
    }

    public function testForgedServiceIdsAreRejected()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->service(11, 2, 'Active');         // other client
        $this->f->service(12, 1, 'Active');         // same client but not on the invoice
        foreach (array(11, 12, 999, 10 => 0) as $forged) {
            $r = $this->f->pause(1, array($forged));
            $this->assertFalse($r['ok'], (string) $forged);
        }
        $this->assertSame('invalid_service', $this->f->pause(1, array(11))['code']);
        $this->assertSame('invalid_service', $this->f->pause(1, array(12, 10))['code']);
        $this->assertNull($this->record(1), 'nothing is saved when validation fails');
        $this->assertCount(0, $this->f->gw->overrideWrites);
        $this->assertContains('security_denied', $this->f->store->actions(1));
    }

    public function testHostingRequiresAReminderPauseAndASelection()
    {
        $this->f->hostedInvoice(1, 10);
        $this->assertSame('hosting_requires_pause', $this->f->rm->savePause(1, 1, array('hosting' => true, 'hosting_form' => true, 'services' => array(10)))['code']);
        $this->assertSame('select_services', $this->f->rm->savePause(1, 1, array('pause' => true, 'hosting' => true, 'hosting_form' => true, 'services' => array()))['code']);
        $this->assertNull($this->record(1));
    }

    public function testProtectingAndUnprotectingThroughTheSettingsForm()
    {
        $this->f->hostedInvoice(1, 10);
        $r = $this->f->pause(1, array(10));
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(1, $this->f->gw->override(10)['status']);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));

        // Saving the form without the hosting section leaves protection alone.
        $this->f->rm->savePause(1, 1, array('reason' => 'note'));
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));

        // Unticking "Do not suspend hosting" releases it and restores the service.
        $this->f->rm->savePause(1, 1, array('hosting_form' => true, 'reason' => 'note'));
        $this->assertSame(array(), $this->f->rm->protectedServiceIds(1));
        $this->assertSame(0, $this->f->gw->override(10)['status']);
        $this->assertSame('paused', $this->record(1)['status'], 'reminders stay paused');
    }

    public function testAHostingFailureNeverBlocksTheReminderPause()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->gw->overrideBehaviour = function () {
            return 'fail';
        };
        $r = $this->f->pause(1, array(10));
        $this->assertTrue($r['ok']);
        $this->assertSame('saved_with_hosting_errors', $r['code']);
        $this->assertArrayHasKeyCompat(10, $r['failures']);
        $this->assertSame('paused', $this->record(1)['status']);
        $this->assertSame(array(), $this->f->rm->protectedServiceIds(1));
    }

    private function assertArrayHasKeyCompat($key, array $array)
    {
        $this->assertTrue(array_key_exists($key, $array), 'missing key ' . $key);
    }

    /* ---------------------------- resume ---------------------------- */

    public function testResumeUpdatesTheDueDateAndSendsTheReminder()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->pause(1, array(10));
        $r = $this->f->rm->resume(1, 1, $this->resumeInput(1));
        $this->assertTrue($r['ok'], $r['message']);

        $inv = $this->f->gw->invoices[1];
        $this->assertSame('2026-12-11', $inv['duedate']);
        $this->assertSame('Unpaid', $inv['status']);
        $this->assertSame(50000.0, $inv['total']);
        $this->assertSame(25000.0, $inv['balance']);

        $rec = $this->record(1);
        $this->assertSame('resumed', $rec['status']);
        $this->assertSame(0, $rec['reminders_paused']);
        $this->assertSame('2026-12-01', $rec['original_due_date']);
        $this->assertSame('2026-12-11', $rec['resumed_due_date']);
        $this->assertSame('date', $rec['hosting_release_mode']);
        $this->assertSame('2026-12-18', $rec['hosting_release_date']);
        $this->assertSame('sent', $rec['email_status']);
        $this->assertSame(array(1), $this->f->gw->emails);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1), 'protection kept until the chosen release');
        foreach (array('invoice_due_date_changed', 'reminders_resumed', 'reminder_sent') as $action) {
            $this->assertContains($action, $this->f->store->actions(1));
        }
    }

    public function testResumeWithoutTheImmediateReminder()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $r = $this->f->rm->resume(1, 1, $this->resumeInput(1, array('send_email' => false)));
        $this->assertTrue($r['ok']);
        $this->assertSame(array(), $this->f->gw->emails);
        $this->assertNull($this->record(1)['email_status']);
        $this->assertNull($this->record(1)['hosting_release_mode'], 'no hosting protection => no mode');
    }

    public function testRepeatedSubmissionIsHarmless()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $input = $this->resumeInput(1);
        $this->assertTrue($this->f->rm->resume(1, 1, $input)['ok']);
        $second = $this->f->rm->resume(1, 1, $input);
        $this->assertFalse($second['ok']);
        $this->assertContains($second['code'], array('duplicate_submit', 'not_paused'));
        $this->assertCount(1, $this->f->gw->dueDateWrites);
        $this->assertCount(1, $this->f->gw->emails);
    }

    public function testAMissingOrForgedFormTokenIsRefusedBeforeAnythingChanges()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $this->f->rm->issueNonce(1);
        foreach (array('', 'forged', null) as $nonce) {
            $r = $this->f->rm->resume(1, 1, $this->resumeInput(1, array('nonce' => (string) $nonce)));
            $this->assertSame('duplicate_submit', $r['code']);
        }
        $this->assertCount(0, $this->f->gw->dueDateWrites);
        $this->assertSame('paused', $this->record(1)['status']);
    }

    public function testInvalidInputDoesNotConsumeTheToken()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $nonce = $this->f->rm->issueNonce(1);
        $bad = $this->f->rm->resume(1, 1, array('due_date' => '2026-12-01', 'nonce' => $nonce, 'send_email' => true));
        $this->assertSame('due_date_past', $bad['code']);
        $bad = $this->f->rm->resume(1, 1, array('due_date' => 'soon', 'nonce' => $nonce));
        $this->assertSame('due_date_invalid', $bad['code']);
        $good = $this->f->rm->resume(1, 1, array('due_date' => '2026-12-04', 'nonce' => $nonce, 'send_email' => false));
        $this->assertTrue($good['ok'], 'today is a valid due date');
        $this->assertSame('2026-12-04', $this->f->gw->invoices[1]['duedate']);
    }

    public function testResumeValidatesTheHostingChoice()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->pause(1, array(10));
        $this->assertSame('hosting_mode_invalid', $this->f->rm->resume(1, 1, $this->resumeInput(1, array('hosting_mode' => 'forever')))['code']);
        $this->assertSame('release_date_past', $this->f->rm->resume(1, 1, $this->resumeInput(1, array('hosting_date' => '2026-12-01')))['code']);
        $this->assertSame('release_date_invalid', $this->f->rm->resume(1, 1, $this->resumeInput(1, array('hosting_date' => '31/12/2026')))['code']);
        $this->assertSame('paused', $this->record(1)['status']);
        $this->assertCount(0, $this->f->gw->dueDateWrites);
    }

    public function testResumeCanReleaseHostingImmediately()
    {
        $this->f->hostedInvoice(1, 10, 1, 1, '2027-01-31');
        $this->f->pause(1, array(10));
        $r = $this->f->rm->resume(1, 1, $this->resumeInput(1, array('hosting_mode' => 'immediate')));
        $this->assertTrue($r['ok']);
        $this->assertSame(array(), $this->f->rm->protectedServiceIds(1));
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
        $this->assertSame('immediate', $this->record(1)['hosting_release_mode']);
    }

    public function testResumeCanKeepHostingProtectedUntilPaid()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->pause(1, array(10));
        $this->assertTrue($this->f->rm->resume(1, 1, $this->resumeInput(1, array('hosting_mode' => 'paid')))['ok']);
        $this->assertSame('paid', $this->record(1)['hosting_release_mode']);
        $this->assertNull($this->record(1)['hosting_release_date']);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));
        // Reconciliation never releases an "until paid" protection by date.
        Support::setNow('2027-06-01 10:00:00');
        $this->f->rm->reconcile();
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));
    }

    public function testADueDateApiFailureLeavesTheInvoicePausedAndChangesNothing()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->pause(1, array(10));
        $this->f->gw->dueDateBehaviour = 'fail';
        $r = $this->f->rm->resume(1, 1, $this->resumeInput(1));
        $this->assertFalse($r['ok']);
        $this->assertSame('due_date_failed', $r['code']);
        $this->assertSame('paused', $this->record(1)['status']);
        $this->assertSame(1, $this->record(1)['reminders_paused']);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));
        $this->assertSame(array(), $this->f->gw->emails, 'no reminder when the due date failed');
        $this->assertSame('2026-12-01', $this->f->gw->invoices[1]['duedate']);
        $this->assertContains('due_date_update_failed', $this->f->store->actions(1));
    }

    public function testASuccessfulApiCallThatDidNotChangeTheDueDateIsTreatedAsAFailure()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $this->f->gw->dueDateBehaviour = 'noop';
        $r = $this->f->rm->resume(1, 1, $this->resumeInput(1));
        $this->assertFalse($r['ok']);
        $this->assertSame('paused', $this->record(1)['status']);
    }

    public function testIfTheRecordCannotBeUpdatedTheDueDateIsRevertedAndRemindersStayPaused()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $this->f->store->failSaveRecordWhen = function (array $fields) {
            return isset($fields['status']) && $fields['status'] === 'resumed';
        };
        $r = $this->f->rm->resume(1, 1, $this->resumeInput(1));
        $this->assertFalse($r['ok']);
        $this->assertSame('resume_failed', $r['code']);
        $this->assertSame('2026-12-01', $this->f->gw->invoices[1]['duedate'], 'compensating action restored the due date');
        $this->assertSame('paused', $this->record(1)['status']);
        $this->assertSame(array(), $this->f->gw->emails);
    }

    public function testResumeRefusesAnInvoiceThatIsNoLongerOpen()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $this->f->gw->invoices[1]['status'] = 'Paid';
        $this->f->gw->invoices[1]['balance'] = 0.0;
        $this->assertSame('invoice_not_open', $this->f->rm->resume(1, 1, $this->resumeInput(1))['code']);
        $this->f->invoice(2);
        $this->assertSame('not_paused', $this->f->rm->resume(2, 1, array('nonce' => 'x', 'due_date' => '2026-12-11'))['code']);
    }

    /* ------------------------ email failure ------------------------ */

    public function testEmailFailureIsReportedHonestlyAndCanBeRetriedSafely()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $this->f->gw->failEmail = true;
        $r = $this->f->rm->resume(1, 1, $this->resumeInput(1));
        $this->assertTrue($r['ok'], 'reminders are resumed even when the email fails');
        $this->assertSame('failed', $r['email']['status']);
        $this->assertSame('SMTP unavailable', $r['email']['error']);
        $rec = $this->record(1);
        $this->assertSame('resumed', $rec['status']);
        $this->assertSame('failed', $rec['email_status']);
        $this->assertSame('SMTP unavailable', $rec['email_error']);
        $this->assertContains('reminder_send_failed', $this->f->store->actions(1));
        $this->assertNotContains('reminder_sent', $this->f->store->actions(1));

        // Retry with a wrong token does nothing.
        $this->f->gw->failEmail = false;
        $this->assertSame('duplicate_submit', $this->f->rm->retryEmail(1, 1, 'forged')['code']);
        $this->assertCount(0, $this->f->gw->emails);

        $nonce = $this->f->rm->issueNonce(1);
        $retry = $this->f->rm->retryEmail(1, 1, $nonce);
        $this->assertTrue($retry['ok'], $retry['message']);
        $this->assertSame(array(1), $this->f->gw->emails);
        $this->assertSame('sent', $this->record(1)['email_status']);

        // No duplicate once sent, even with a replayed token.
        $this->assertSame('email_already_sent', $this->f->rm->retryEmail(1, 1, $nonce)['code']);
        $this->assertCount(1, $this->f->gw->emails);
    }

    public function testRetryIsNotOfferedWhenNothingFailed()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $this->f->rm->resume(1, 1, $this->resumeInput(1, array('send_email' => false)));
        $this->assertSame('email_not_retryable', $this->f->rm->retryEmail(1, 1, (string) $this->f->rm->issueNonce(1))['code']);
        $this->f->invoice(2);
        $this->f->pause(2);
        $this->assertSame('not_resumed', $this->f->rm->retryEmail(2, 1, 'x')['code']);
    }

    public function testAnAbandonedSendingStateRequiresAStalenessPeriodBeforeRetry()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        $this->f->rm->resume(1, 1, $this->resumeInput(1, array('send_email' => false)));
        $this->f->store->saveRecord(1, array('email_status' => 'sending', 'email_attempted_at' => Support::now()));
        $this->assertSame('email_not_retryable', $this->f->rm->retryEmail(1, 1, (string) $this->f->rm->issueNonce(1))['code']);
        $this->f->advance(400);
        $this->assertTrue($this->f->rm->retryEmail(1, 1, (string) $this->f->rm->issueNonce(1))['ok']);
        $this->assertCount(1, $this->f->gw->emails);
    }

    /* ----------------------------- cleanup ----------------------------- */

    public function testFullPaymentEndsThePauseAndRestoresHostingExactlyOnce()
    {
        $this->f->hostedInvoice(1, 10, 1, 1, '2027-01-31');
        $this->f->pause(1, array(10));
        $r = $this->f->rm->cleanupInvoice(1, 'paid');
        $this->assertTrue($r['changed']);
        $rec = $this->record(1);
        $this->assertSame('completed', $rec['status']);
        $this->assertSame(0, $rec['reminders_paused']);
        $this->assertSame('paid', $rec['completed_reason']);
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
        $this->assertContains('reminders_paused', $this->f->store->actions(1), 'history is retained');
        $this->assertContains('invoice_closed', $this->f->store->actions(1));

        $logs = count($this->f->store->logs);
        $writes = count($this->f->gw->overrideWrites);
        $again = $this->f->rm->cleanupInvoice(1, 'paid');
        $this->assertFalse($again['changed'], 'idempotent');
        $this->assertCount($logs, $this->f->store->logs);
        $this->assertCount($writes, $this->f->gw->overrideWrites);
    }

    public function testCleanupOfAnUnmanagedInvoiceDoesNothing()
    {
        $this->f->invoice(7);
        $this->assertFalse($this->f->rm->cleanupInvoice(7, 'paid')['changed']);
        $this->assertNull($this->record(7));
    }

    public function testClosingOneInvoiceKeepsProtectionNeededByAnother()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->invoice(2, 1, 'Unpaid', 100, 100, '2026-12-01', array($this->f->item('Hosting', 10, 99)));
        $this->f->pause(1, array(10));
        $this->f->pause(2, array(10));
        $this->f->rm->cleanupInvoice(1, 'paid');
        $this->assertSame(1, $this->f->gw->override(10)['status']);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(2));
        $this->f->rm->cleanupInvoice(2, 'cancelled');
        $this->assertSame(0, $this->f->gw->override(10)['status']);
    }

    public function testPartialPaymentsNeverResumeOrReleaseAnything()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->pause(1, array(10));
        $this->f->gw->invoices[1]['balance'] = 5000.0;   // another partial payment arrives
        $summary = $this->f->rm->reconcile();
        $this->assertSame(0, $summary['cleaned']);
        $this->assertSame('paused', $this->record(1)['status']);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));
    }

    public function testReconciliationClosesPaidCancelledRefundedAndDeletedInvoices()
    {
        foreach (array(1 => 'Paid', 2 => 'Cancelled', 3 => 'Refunded', 4 => 'Unpaid', 5 => 'Unpaid') as $id => $status) {
            $this->f->invoice($id);
            $this->f->pause($id);
            $this->f->gw->invoices[$id]['status'] = $status;
        }
        unset($this->f->gw->invoices[5]); // deleted
        $summary = $this->f->rm->reconcile();
        $this->assertSame(4, $summary['cleaned']);
        $this->assertSame('paid', $this->record(1)['completed_reason']);
        $this->assertSame('cancelled', $this->record(2)['completed_reason']);
        $this->assertSame('refunded', $this->record(3)['completed_reason']);
        $this->assertSame('paused', $this->record(4)['status']);
        $this->assertSame('deleted', $this->record(5)['completed_reason']);

        $logs = count($this->f->store->logs);
        $this->assertSame(0, $this->f->rm->reconcile()['cleaned']);
        $this->assertCount($logs, $this->f->store->logs, 'a quiet second run does not log');
    }

    public function testAReopenedInvoiceIsNeverReprotectedAutomatically()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->pause(1, array(10));
        $this->f->rm->cleanupInvoice(1, 'paid');
        $this->f->gw->invoices[1]['status'] = 'Unpaid';
        $this->f->gw->invoices[1]['balance'] = 100.0;
        $this->f->rm->onInvoiceReopened(1);
        $this->f->rm->reconcile();
        $this->assertSame('completed', $this->record(1)['status']);
        $this->assertSame(0, $this->f->gw->override(10)['status']);
        $this->assertContains('invoice_reopened', $this->f->store->actions(1));
        // An administrator can deliberately pause it again.
        $this->assertTrue($this->f->pause(1)['ok']);
        $this->assertSame('paused', $this->record(1)['status']);
        $this->assertNull($this->record(1)['completed_at']);
    }

    public function testASplitInvoiceIsFlaggedAndNothingIsTransferred()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->invoice(2);
        $this->f->pause(1, array(10));
        $this->f->rm->onInvoiceSplit(1, 2);
        $this->assertSame(1, $this->record(1)['needs_review']);
        $this->assertContains('#2', $this->record(1)['review_note']);
        $this->assertNull($this->record(2));
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));
        $this->assertTrue($this->f->rm->clearReview(1, 1)['ok']);
        $this->assertSame(0, $this->record(1)['needs_review']);
        $this->assertFalse($this->f->rm->clearReview(99, 1)['ok']);
    }

    public function testStructuralChangesAreFlaggedByReconciliation()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->hostedInvoice(2, 11);
        $this->f->pause(1, array(10));
        $this->f->pause(2, array(11));
        $this->f->gw->invoices[1]['userid'] = 2;          // invoice reassigned to another client
        $this->f->gw->invoices[2]['items'] = array();     // hosting item removed / merged away
        $summary = $this->f->rm->reconcile();
        $this->assertSame(2, $summary['flagged']);
        $this->assertSame(1, $this->record(1)['needs_review']);
        $this->assertSame(1, $this->record(2)['needs_review']);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1), 'protection not silently moved or removed');
        $this->assertSame(array(11), $this->f->rm->protectedServiceIds(2));
    }

    public function testScheduledHostingReleaseHappensOnTheChosenDateOnly()
    {
        $this->f->hostedInvoice(1, 10, 1, 1, '2027-01-31');
        $this->f->pause(1, array(10));
        $this->f->rm->resume(1, 1, $this->resumeInput(1, array('hosting_date' => '2026-12-18')));

        Support::setNow('2026-12-17 23:00:00');
        $this->assertSame(0, $this->f->rm->reconcile()['scheduled_releases']);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));

        Support::setNow('2026-12-18 03:00:00');
        $this->assertSame(1, $this->f->rm->reconcile()['scheduled_releases']);
        $this->assertSame(array(), $this->f->rm->protectedServiceIds(1));
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
        $this->assertSame('done', $this->record(1)['hosting_release_mode']);
        $this->assertSame('resumed', $this->record(1)['status'], 'reminders keep running normally');
        $this->assertSame(0, $this->f->rm->reconcile()['scheduled_releases']);
    }

    public function testScheduledReleaseKeepsAServiceThatAnotherInvoiceStillNeeds()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->invoice(2, 1, 'Unpaid', 100, 100, '2026-12-01', array($this->f->item('Hosting', 10, 99)));
        $this->f->pause(1, array(10));
        $this->f->pause(2, array(10));
        $this->f->rm->resume(1, 1, $this->resumeInput(1, array('hosting_date' => '2026-12-10')));
        Support::setNow('2026-12-10 03:00:00');
        $this->f->rm->reconcile();
        $this->assertSame(array(), $this->f->rm->protectedServiceIds(1));
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(2));
        $this->assertSame(1, $this->f->gw->override(10)['status'], 'still protected for invoice 2');
    }

    public function testPaymentBeforeTheReleaseDateReleasesImmediately()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->pause(1, array(10));
        $this->f->rm->resume(1, 1, $this->resumeInput(1));
        $this->f->rm->cleanupInvoice(1, 'paid');
        $this->assertSame(0, $this->f->gw->override(10)['status']);
        Support::setNow('2026-12-30 03:00:00');
        $this->assertSame(0, $this->f->rm->reconcile()['scheduled_releases'], 'nothing left to release');
    }

    public function testOrphanedClaimsOfClosedInvoicesAreReleased()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->pause(1, array(10));
        // Simulate a crash after the record was closed but before the release finished.
        $this->f->store->saveRecord(1, array('status' => 'completed', 'reminders_paused' => 0));
        $summary = $this->f->rm->reconcile();
        $this->assertSame(1, $summary['orphans']);
        $this->assertSame(0, $this->f->gw->override(10)['status']);
    }

    public function testReleaseHostingRequiresAClaimOfThatInvoice()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->service(11, 1, 'Active');
        $this->f->pause(1, array(10));
        $forged = $this->f->rm->releaseHosting(1, 11, 1);
        $this->assertFalse($forged['ok']);
        $this->assertSame('invalid_service', $forged['code']);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));
        $this->assertTrue($this->f->rm->releaseHosting(1, 10, 1)['ok']);
        $this->assertSame('paused', $this->record(1)['status'], 'reminders stay paused when only hosting is released');
        $this->assertSame(0, $this->f->gw->override(10)['status']);
    }

    /* ---------------------------- dashboard ---------------------------- */

    public function testDashboardRowsAndPerCurrencyTotals()
    {
        $this->f->hostedInvoice(1, 10);
        $this->f->invoice(2, 2, 'Unpaid', 200, 150);
        $this->f->invoice(3, 1, 'Unpaid', 300, 300);
        $this->f->pause(1, array(10));
        $this->f->pause(2);
        $this->f->pause(3);
        $this->f->rm->cleanupInvoice(3, 'paid');
        Support::setNow('2026-12-14 10:00:00');
        $rows = $this->f->rm->dashboardRows();
        $this->assertCount(3, $rows);
        $this->assertSame(10, $rows[0]['days_paused']);
        $this->assertSame(1, $rows[0]['hosting_active']);
        $this->assertSame('INR', $rows[0]['currency_code']);
        $this->assertSame(25000.0, $rows[0]['balance']);
        $this->assertSame(25000.0, $rows[0]['paid']);
        $this->assertSame('completed', $rows[2]['status']);

        $summary = Support::summarize($rows, $this->f->rm->protectedServiceCount(), $this->f->rm->stateIssueCount());
        $this->assertSame(2, $summary['paused']);
        $this->assertSame(25000.0, $summary['balance_by_currency']['INR']['amount']);
        $this->assertSame(150.0, $summary['balance_by_currency']['USD']['amount']);
        $this->assertSame(1, $summary['protected_services']);
    }

    public function testAMissingInvoiceIsFlaggedOnTheDashboard()
    {
        $this->f->invoice(1);
        $this->f->pause(1);
        unset($this->f->gw->invoices[1]);
        $rows = $this->f->rm->dashboardRows();
        $this->assertFalse($rows[0]['invoice_found']);
        $this->assertTrue(Support::rowNeedsAttention($rows[0]));
    }
}
