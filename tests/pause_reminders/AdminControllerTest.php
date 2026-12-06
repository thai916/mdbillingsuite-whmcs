<?php
/**
 * Admin pages: every page renders without PHP notices, output is escaped,
 * state changes need POST, and forged input is refused.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use MdBillingSuite\PauseReminders\AdminController;
use MdBillingSuite\PauseReminders\Support;

class AdminControllerTest extends TestCase
{
    /** @var Fixture */
    private $f;

    protected function setUp()
    {
        $this->f = new Fixture();
        $this->f->hostedInvoice(1, 10);
        $this->f->invoice(2, 2, 'Unpaid', 200, 150);
        $this->f->gw->services[10]['overideautosuspend'] = 1;
        $this->f->gw->services[10]['overidesuspenduntil'] = '2027-01-31';
    }

    private function controller()
    {
        return new AdminController(
            $this->f->rm,
            $this->f->hosting,
            $this->f->store,
            $this->f->gw,
            'addonmodules.php?module=pause_reminders',
            1,
            'TOKEN123',
            45
        );
    }

    private function get(array $query)
    {
        return $this->controller()->dispatch($query, array(), false);
    }

    private function post(array $query, array $post)
    {
        return $this->controller()->dispatch($query, $post, true);
    }

    public function testEveryPageRendersWithoutNotices()
    {
        $this->f->pause(1, array(10));
        $this->f->pause(2);
        foreach (array(
            array(),
            array('action' => 'dashboard', 'filter' => 'paused', 'q' => 'client', 'sort' => 'balance', 'dir' => 'asc'),
            array('action' => 'dashboard', 'filter' => 'bogus', 'p' => '99'),
            array('action' => 'invoice', 'invoiceid' => '1'),
            array('action' => 'invoice', 'invoiceid' => '2'),
            array('action' => 'invoice', 'invoiceid' => '404'),
            array('action' => 'resume', 'invoiceid' => '1'),
            array('action' => 'resume', 'invoiceid' => '404'),
            array('action' => 'history'),
            array('action' => 'history', 'invoiceid' => '1', 'p' => '2'),
            array('action' => 'hosting'),
            array('action' => 'does-not-exist'),
        ) as $query) {
            $html = $this->get($query);
            $this->assertContains('md-pr', $html, json_encode($query));
            $this->assertContains('Development preview.', $html);
        }
    }

    public function testDashboardShowsTheSummaryAndRows()
    {
        $this->f->pause(1, array(10));
        $this->f->pause(2);
        $html = $this->get(array());
        $this->assertContains('Invoices with paused reminders', $html);
        $this->assertContains('Rs 25,000.00', $html);
        $this->assertContains('$150.00', $html);
        $this->assertContains('Client One', $html);
        $this->assertContains('1 protected', $html);
        $filtered = $this->get(array('filter' => 'hosting'));
        $this->assertContains('Client One', $filtered);
        $this->assertNotContains('Client Two', $filtered);
    }

    public function testLongPauseIndicatorIsInformationalOnly()
    {
        $this->f->pause(1);
        Support::setNow('2027-01-30 10:00:00'); // 57 days later
        $html = $this->get(array());
        $this->assertContains('45+ days', $html);
        $this->assertSame('paused', $this->f->store->getRecord(1)['status'], 'nothing changes automatically');
    }

    public function testInvoicePageShowsTheControlsAndEscapesUserInput()
    {
        $this->f->pause(1, array(10), 1, '<script>alert(1)</script>');
        $html = $this->get(array('action' => 'invoice', 'invoiceid' => '1'));
        $this->assertNotContains('<script>alert(1)</script>', $html);
        $this->assertContains('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertContains('name="token" value="TOKEN123"', $html);
        $this->assertContains('Pause payment reminders', $html);
        $this->assertContains('Resume Payment Reminders', $html);
        $this->assertContains('Manual reminders are blocked too.', $html);
        $this->assertContains('late fees, automatic payment capture', $html);
        $this->assertContains('Existing override will be preserved', $html);
        $this->assertContains('Experimental', $html);
    }

    public function testHostingSectionExplainsWhyItIsUnavailable()
    {
        $this->f->invoice(3, 1, 'Unpaid', 100, 100);
        $html = $this->get(array('action' => 'invoice', 'invoiceid' => '3'));
        $this->assertContains('no hosting service that can be reliably identified', $html);

        $f = new Fixture(false);
        $f->hostedInvoice(1, 10);
        $c = new AdminController($f->rm, $f->hosting, $f->store, $f->gw, 'addonmodules.php?module=pause_reminders', 1, 'T', 45);
        $this->assertContains('Hosting protection is disabled', $c->dispatch(array('action' => 'invoice', 'invoiceid' => '1'), array(), false));
    }

    public function testPaidInvoiceCannotBePausedFromTheForm()
    {
        $this->f->invoice(5, 1, 'Paid', 100, 0);
        $html = $this->get(array('action' => 'invoice', 'invoiceid' => '5'));
        $this->assertContains('only be paused on an Unpaid invoice', $html);
        $this->assertNotContains('name="do" value="save_settings"', $html);
    }

    public function testSavingThroughThePostHandler()
    {
        $html = $this->post(array('action' => 'invoice', 'invoiceid' => '1'), array(
            'do' => 'save_settings', 'pause' => '1', 'reason' => 'Design phase',
            'hosting_form' => '1', 'hosting' => '1', 'services' => array('10'),
        ));
        $this->assertContains('Settings saved.', $html);
        $this->assertSame('paused', $this->f->store->getRecord(1)['status']);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));
    }

    public function testStateChangingActionsIgnoreGetRequests()
    {
        $this->f->hostedInvoice(1, 10);
        $this->controller()->dispatch(array('action' => 'invoice', 'invoiceid' => '1'), array('do' => 'save_settings', 'pause' => '1'), false);
        $this->assertNull($this->f->store->getRecord(1), 'POST data is ignored unless the request is a POST');
        $this->get(array('action' => 'invoice', 'invoiceid' => '1', 'do' => 'save_settings', 'pause' => '1'));
        $this->assertNull($this->f->store->getRecord(1));
    }

    public function testForgedServiceInThePostHandlerIsRefused()
    {
        $html = $this->post(array('action' => 'invoice', 'invoiceid' => '1'), array(
            'do' => 'save_settings', 'pause' => '1', 'hosting_form' => '1', 'hosting' => '1', 'services' => array('999'),
        ));
        $this->assertContains('not an eligible service', $html);
        $this->assertNull($this->f->store->getRecord(1));
        $html = $this->post(array('action' => 'hosting'), array('do' => 'force_restore', 'service_id' => '999'));
        $this->assertContains('not an eligible service', $html);
        $html = $this->post(array('action' => 'invoice', 'invoiceid' => '1'), array('do' => 'something-else'));
        $this->assertContains('Unknown action.', $html);
    }

    public function testReleaseNeverMeansAllUnlessExplicit()
    {
        $this->f->pause(1, array(10));
        $this->post(array('action' => 'invoice', 'invoiceid' => '1'), array('do' => 'release_hosting'));
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1), 'missing service_id releases nothing');
        $html = $this->post(array('action' => 'invoice', 'invoiceid' => '1'), array('do' => 'release_hosting', 'service_id' => '777'));
        $this->assertContains('not an eligible service', $html);
        $this->assertSame(array(10), $this->f->rm->protectedServiceIds(1));
        $this->post(array('action' => 'invoice', 'invoiceid' => '1'), array('do' => 'release_hosting', 'service_id' => 'all'));
        $this->assertSame(array(), $this->f->rm->protectedServiceIds(1));
        $this->assertSame('2027-01-31', $this->f->gw->override(10)['date']);
    }

    public function testResumeFlowThroughThePostHandler()
    {
        $this->f->pause(1, array(10));
        $page = $this->get(array('action' => 'resume', 'invoiceid' => '1'));
        $this->assertContains('Send payment reminder immediately', $page);
        $this->assertContains('2026-12-11', $page, 'default due date is seven days from today');
        $this->assertContains('2026-12-18', $page, 'default hosting release is seven days after the new due date');
        $this->assertContains('Keep hosting protected until this invoice is fully paid', $page);
        $this->assertContains('Release hosting protection immediately', $page);
        $nonce = $this->f->store->getRecord(1)['resume_nonce'];
        $this->assertNotNull($nonce);

        $html = $this->post(array('action' => 'resume', 'invoiceid' => '1'), array(
            'do' => 'resume', 'due_date' => '2026-12-11', 'send_email' => '1', 'hosting_mode' => 'date',
            'hosting_date' => '2026-12-18', 'nonce' => $nonce,
        ));
        $this->assertContains('Payment reminders resumed.', $html);
        $this->assertContains('The payment reminder email was sent.', $html);
        $this->assertSame(array(1), $this->f->gw->emails);

        // Re-posting the same form is refused and sends nothing.
        $again = $this->post(array('action' => 'resume', 'invoiceid' => '1'), array(
            'do' => 'resume', 'due_date' => '2026-12-11', 'send_email' => '1', 'nonce' => $nonce,
        ));
        $this->assertCount(1, $this->f->gw->emails);
        $this->assertContains('alert-danger', $again);
    }

    public function testFailedResumeKeepsTheFormValuesAndShowsTheError()
    {
        $this->f->pause(1);
        $this->f->gw->dueDateBehaviour = 'fail';
        $nonce = $this->f->rm->issueNonce(1);
        $html = $this->post(array('action' => 'resume', 'invoiceid' => '1'), array(
            'do' => 'resume', 'due_date' => '2026-12-20', 'nonce' => $nonce,
        ));
        $this->assertContains('reminders were NOT resumed', $html);
        $this->assertContains('value="2026-12-20"', $html);
    }

    public function testEmailFailureIsShownAndARetryButtonAppears()
    {
        $this->f->pause(1);
        $this->f->gw->failEmail = true;
        $nonce = $this->f->rm->issueNonce(1);
        $html = $this->post(array('action' => 'resume', 'invoiceid' => '1'), array(
            'do' => 'resume', 'due_date' => '2026-12-11', 'send_email' => '1', 'nonce' => $nonce,
        ));
        $this->assertContains('payment reminder email failed: SMTP unavailable', $html);
        $page = $this->get(array('action' => 'invoice', 'invoiceid' => '1'));
        $this->assertContains('name="do" value="retry_email"', $page);
    }

    public function testHostingPageActionsWork()
    {
        $this->f->pause(1, array(10));
        $this->f->gw->services[10]['overidesuspenduntil'] = '2028-05-05';
        $this->f->rm->releaseHosting(1, null, 1);      // conflict raised
        $page = $this->get(array('action' => 'hosting'));
        $this->assertContains('Conflict - review required', $page);
        $this->assertContains('name="do" value="force_restore"', $page);
        $this->assertContains('name="do" value="accept_current"', $page);
        $this->assertContains('Prepare for deactivation', $page);
        $html = $this->post(array('action' => 'hosting'), array('do' => 'force_restore', 'service_id' => '10'));
        $this->assertContains('Original auto-suspend settings restored', $html);
        $this->assertSame('2027-01-31', $this->f->gw->override(10)['date']);
    }

    public function testPrepareForDeactivationPage()
    {
        $this->f->pause(1, array(10));
        $html = $this->post(array('action' => 'hosting'), array('do' => 'prepare_deactivation'));
        $this->assertContains('safely', $html);
        $this->assertSame('2027-01-31', $this->f->gw->override(10)['date']);
        $this->f->hostedInvoice(3, 11);
        $this->f->pause(3, array(11));
        $this->f->gw->services[11]['overidesuspenduntil'] = '2029-09-09';
        $html = $this->post(array('action' => 'hosting'), array('do' => 'prepare_deactivation'));
        $this->assertContains('still need review', $html);
    }

    public function testReconcileButton()
    {
        $this->f->pause(1);
        $this->f->gw->invoices[1]['status'] = 'Paid';
        $html = $this->post(array(), array('do' => 'reconcile'));
        $this->assertContains('Reconciliation finished. Closed: 1', $html);
        $this->assertSame('completed', $this->f->store->getRecord(1)['status']);
    }

    public function testHistoryPage()
    {
        $this->f->pause(1);
        $html = $this->get(array('action' => 'history', 'invoiceid' => '1'));
        $this->assertContains('Reminders paused', $html);
        $this->assertContains('Project in progress', $html);
    }
}
