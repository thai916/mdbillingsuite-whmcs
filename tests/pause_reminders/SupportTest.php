<?php
/**
 * Pure helper tests: template allowlist, dates, override state, list helpers.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use MdBillingSuite\PauseReminders\Support;

class SupportTest extends TestCase
{
    public function testBuiltInTemplatesAreTheFourStandardReminders()
    {
        $this->assertSame(array(
            'Invoice Payment Reminder',
            'First Invoice Overdue Notice',
            'Second Invoice Overdue Notice',
            'Third Invoice Overdue Notice',
        ), Support::builtInTemplates());
    }

    public function testTemplateMatchingIsExactAndCaseSensitive()
    {
        $this->assertTrue(Support::templateMatches('Invoice Payment Reminder', array()));
        $this->assertTrue(Support::templateMatches('Third Invoice Overdue Notice', array()));
        $this->assertFalse(Support::templateMatches('invoice payment reminder', array()));
        $this->assertFalse(Support::templateMatches('Invoice Payment Reminder ', array()));
        $this->assertFalse(Support::templateMatches('Invoice Payment', array()));
        $this->assertFalse(Support::templateMatches('Invoice Created', array()));
        $this->assertFalse(Support::templateMatches('Invoice Payment Confirmation', array()));
        $this->assertFalse(Support::templateMatches('Invoice Payment Receipt', array()));
        $this->assertFalse(Support::templateMatches('Hosting Account Welcome Email', array()));
        $this->assertFalse(Support::templateMatches('', array()));
        $this->assertFalse(Support::templateMatches(null, array()));
        $this->assertFalse(Support::templateMatches(123, array()));
    }

    public function testExtraTemplatesAreExactMatchesOnly()
    {
        $extra = Support::parseTemplateList("Credit Card Payment Due\r\n  Custom Overdue Notice  \n\nCredit Card Payment Due\n");
        $this->assertSame(array('Credit Card Payment Due', 'Custom Overdue Notice'), $extra);
        $this->assertTrue(Support::templateMatches('Custom Overdue Notice', $extra));
        $this->assertFalse(Support::templateMatches('Custom Overdue', $extra));
        $this->assertFalse(Support::templateMatches('Invoice Created', $extra));
        $this->assertSame(array(), Support::parseTemplateList(''));
        $this->assertSame(array(), Support::parseTemplateList(str_repeat('x', 500)));
    }

    public function testParseDateIsStrict()
    {
        $this->assertSame('2026-12-04', Support::parseDate('2026-12-04'));
        $this->assertSame('2026-12-04', Support::parseDate(' 2026-12-04 '));
        $this->assertNull(Support::parseDate('2026-02-30'));
        $this->assertNull(Support::parseDate('2026-2-3'));
        $this->assertNull(Support::parseDate('04/12/2026'));
        $this->assertNull(Support::parseDate('0000-00-00'));
        $this->assertNull(Support::parseDate(''));
        $this->assertNull(Support::parseDate(null));
        $this->assertNull(Support::parseDate(array('2026-12-04')));
    }

    public function testFutureDateValidation()
    {
        $today = '2026-12-04';
        $this->assertTrue(Support::validateFutureDate('2026-12-04', $today)['ok']);
        $this->assertTrue(Support::validateFutureDate('2027-01-10', $today)['ok']);
        $this->assertSame('past', Support::validateFutureDate('2026-12-03', $today)['error']);
        $this->assertSame('invalid', Support::validateFutureDate('tomorrow', $today)['error']);
        $this->assertSame('invalid', Support::validateFutureDate('2026-13-01', $today)['error']);
    }

    public function testDateMath()
    {
        $this->assertSame('2026-12-11', Support::addDays('2026-12-04', 7));
        $this->assertSame('2027-01-01', Support::addDays('2026-12-25', 7));
        $this->assertSame(7, Support::daysBetween('2026-12-04', '2026-12-11'));
        $this->assertSame(-3, Support::daysBetween('2026-12-04', '2026-12-01'));
        $this->assertSame(0, Support::daysBetween('2026-12-04 23:59:59', '2026-12-04'));
    }

    public function testOverrideNormalisationAndComparison()
    {
        $this->assertSame('0000-00-00', Support::normalizeOverrideDate(null));
        $this->assertSame('0000-00-00', Support::normalizeOverrideDate(''));
        $this->assertSame('0000-00-00', Support::normalizeOverrideDate('0000-00-00'));
        $this->assertSame('0000-00-00', Support::normalizeOverrideDate('0000-00-00 00:00:00'));
        $this->assertSame('2027-01-31', Support::normalizeOverrideDate('2027-01-31'));
        $this->assertSame('2027-01-31', Support::normalizeOverrideDate('2027-01-31 00:00:00'));

        $a = array('status' => 1, 'date' => '2027-01-31');
        $this->assertTrue(Support::overrideEquals($a, array('status' => 1, 'date' => '2027-01-31')));
        $this->assertFalse(Support::overrideEquals($a, array('status' => 1, 'date' => '2027-02-01')));
        $this->assertFalse(Support::overrideEquals($a, array('status' => 0, 'date' => '2027-01-31')));
        $this->assertTrue(Support::overrideEquals(array('status' => 0, 'date' => null), array('status' => 0, 'date' => '0000-00-00')));
    }

    public function testIndefiniteDetection()
    {
        $this->assertTrue(Support::isIndefinite(array('status' => 1, 'date' => '0000-00-00')));
        $this->assertTrue(Support::isIndefinite(array('status' => 1, 'date' => null)));
        $this->assertFalse(Support::isIndefinite(array('status' => 1, 'date' => '2027-01-31')));
        $this->assertFalse(Support::isIndefinite(array('status' => 0, 'date' => '0000-00-00')));
        $service = array('overideautosuspend' => 1, 'overidesuspenduntil' => '0000-00-00');
        $this->assertTrue(Support::isIndefinite(Support::overrideOf($service)));
    }

    public function testInvoiceRules()
    {
        $this->assertTrue(Support::canPause('Unpaid', 25000.0));
        $this->assertFalse(Support::canPause('Unpaid', 0.0));
        $this->assertFalse(Support::canPause('Paid', 100.0));
        $this->assertFalse(Support::canPause('Cancelled', 100.0));
        $this->assertFalse(Support::canPause('Refunded', 100.0));
        $this->assertTrue(Support::isClosedStatus('Paid'));
        $this->assertTrue(Support::isClosedStatus('Cancelled'));
        $this->assertTrue(Support::isClosedStatus('Refunded'));
        $this->assertFalse(Support::isClosedStatus('Unpaid'));
        $this->assertFalse(Support::isClosedStatus('Collections'));
    }

    public function testReleaseWarnings()
    {
        $today = '2026-12-04';
        $settings = array('AutoSuspension' => 'on', 'AutoSuspensionDays' => '5', 'AutoTermination' => 'on', 'AutoTerminationDays' => '30');
        $notDue = array('domainstatus' => 'Active', 'nextduedate' => '2026-12-20');
        $this->assertSame(array(), Support::releaseWarnings($notDue, $settings, $today));

        $overdue = array('domainstatus' => 'Active', 'nextduedate' => '2026-11-20'); // 14 days
        $w = Support::releaseWarnings($overdue, $settings, $today);
        $this->assertContains('warn.service_overdue', $w);
        $this->assertContains('warn.suspension_possible', $w);
        $this->assertNotContains('warn.termination_possible', $w);

        $veryOverdue = array('domainstatus' => 'Active', 'nextduedate' => '2026-10-01');
        $this->assertContains('warn.termination_possible', Support::releaseWarnings($veryOverdue, $settings, $today));

        $this->assertContains('warn.settings_unavailable', Support::releaseWarnings($overdue, array(), $today));
        $this->assertSame(array(), Support::releaseWarnings(array('domainstatus' => 'Suspended', 'nextduedate' => '2026-01-01'), $settings, $today));
    }

    private function rows()
    {
        $base = array(
            'invoice_found' => true, 'needs_review' => 0, 'hosting_issue' => false, 'email_status' => null,
            'hosting_active' => 0, 'resumed_at' => null, 'reason' => '', 'client_name' => 'A', 'invoice_label' => '1',
            'currency_code' => 'INR', 'currency_prefix' => 'Rs ', 'currency_suffix' => '', 'balance' => 0.0,
            'total' => 0.0, 'paid' => 0.0, 'due_date' => '', 'paused_at' => '', 'days_paused' => 0,
        );
        return array(
            array_merge($base, array('invoice_id' => 1, 'status' => 'paused', 'balance' => 25000.0, 'hosting_active' => 1, 'client_name' => 'Zed')),
            array_merge($base, array('invoice_id' => 2, 'status' => 'paused', 'balance' => 100.0, 'currency_code' => 'USD', 'currency_prefix' => '$', 'client_name' => 'Amy', 'invoice_label' => 'INV-2')),
            array_merge($base, array('invoice_id' => 3, 'status' => 'resumed', 'resumed_at' => '2026-12-01 00:00:00', 'balance' => 5000.0, 'email_status' => 'failed')),
            array_merge($base, array('invoice_id' => 4, 'status' => 'completed', 'resumed_at' => '2026-11-01 00:00:00')),
            array_merge($base, array('invoice_id' => 5, 'status' => 'paused', 'needs_review' => 1, 'balance' => 7.0)),
        );
    }

    public function testFilters()
    {
        $ids = function ($filter) {
            $out = array();
            foreach ($this->rows() as $row) {
                if (Support::rowMatchesFilter($row, $filter)) {
                    $out[] = $row['invoice_id'];
                }
            }
            return $out;
        };
        $this->assertSame(array(1, 2, 3, 4, 5), $ids('all'));
        $this->assertSame(array(1, 2, 5), $ids('paused'));
        $this->assertSame(array(1), $ids('hosting'));
        $this->assertSame(array(3, 4), $ids('resumed'));
        $this->assertSame(array(3), $ids('awaiting'));
        $this->assertSame(array(4), $ids('completed'));
        $this->assertSame(array(3, 5), $ids('attention'));
        $this->assertSame(array(1, 2, 3, 4, 5), $ids('bogus-filter'));
    }

    public function testSearchSortAndPagination()
    {
        $rows = $this->rows();
        $found = array_values(array_filter($rows, function ($r) {
            return Support::rowMatchesSearch($r, 'amy');
        }));
        $this->assertCount(1, $found);
        $this->assertCount(1, array_filter($rows, function ($r) {
            return Support::rowMatchesSearch($r, 'INV-2');
        }));

        $sorted = Support::sortRows($rows, 'balance', 'desc');
        $this->assertSame(1, $sorted[0]['invoice_id']);
        $sorted = Support::sortRows($rows, 'client_name', 'asc');
        $this->assertSame(3, $sorted[0]['invoice_id']);              // "A" ties broken by invoice id
        $this->assertSame(1, $sorted[count($sorted) - 1]['invoice_id']); // "Zed" last
        $sorted = Support::sortRows($rows, 'not-a-column', 'asc'); // falls back to invoice id
        $this->assertSame(1, $sorted[0]['invoice_id']);

        $page = Support::paginate($rows, 2, 2);
        $this->assertSame(3, $page['pages']);
        $this->assertSame(2, $page['page']);
        $this->assertCount(2, $page['rows']);
        $this->assertSame(5, $page['total']);
        $this->assertSame(3, Support::paginate($rows, 99, 2)['page']);
        $this->assertSame(1, Support::paginate($rows, -4, 2)['page']);
        $this->assertSame(1, Support::paginate(array(), 1, 25)['pages']);
    }

    public function testSummaryNeverMixesCurrencies()
    {
        $summary = Support::summarize($this->rows(), 2, 1);
        $this->assertSame(3, $summary['paused']);
        $this->assertSame(1, $summary['awaiting']);
        $this->assertSame(2, $summary['protected_services']);
        $this->assertSame(array('INR', 'USD'), array_keys($summary['balance_by_currency']));
        $this->assertSame(25007.0, $summary['balance_by_currency']['INR']['amount']);
        $this->assertSame(100.0, $summary['balance_by_currency']['USD']['amount']);
        $this->assertSame(2 + 1, $summary['attention']); // invoices 3 and 5 + one state issue
    }
}
