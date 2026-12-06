<?php
/**
 * Hosting protection: reference counting, exact restoration, verification of
 * every write, rollback, conflict handling, concurrency and crash recovery.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use MdBillingSuite\PauseReminders\Support;

/** Store whose first insertState() loses a race against another process. */
class RacingStore extends ArrayStore
{
    public $onLostRace = null;
    private $raced = false;

    public function insertState(int $serviceId, array $fields): bool
    {
        if (!$this->raced && $this->onLostRace !== null) {
            $this->raced = true;
            call_user_func($this->onLostRace, $this, $serviceId);
            return false;
        }
        return parent::insertState($serviceId, $fields);
    }
}

class HostingProtectionTest extends TestCase
{
    /** @var Fixture */
    private $f;

    protected function setUp()
    {
        $this->f = new Fixture();
    }

    private function protect($invoiceId, $serviceId, $clientId = 1)
    {
        return $this->f->hosting->protect($invoiceId, $serviceId, $clientId, 1);
    }

    private function release($invoiceId, $serviceId)
    {
        return $this->f->hosting->release($invoiceId, $serviceId, 1, 'test');
    }

    private function stateOf($serviceId)
    {
        return $this->f->store->getState($serviceId)['restoration_status'];
    }

    private function claimOf($invoiceId, $serviceId)
    {
        return $this->f->store->getProtection($invoiceId, $serviceId)['protection_status'];
    }

    public function testProtectCapturesOriginalAppliesAndVerifies()
    {
        $this->f->service(10, 1, 'Active', 0);
        $result = $this->protect(1, 10);
        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame(array('status' => 1, 'date' => '0000-00-00'), $this->f->gw->override(10));
        $state = $this->f->store->getState(10);
        $this->assertSame('protected', $state['restoration_status']);
        $this->assertSame(0, $state['original_override_status']);
        $this->assertSame('active', $this->claimOf(1, 10));
        $this->assertContains('hosting_protection_enabled', $this->f->store->actions(1));
    }

    public function testExistingOverrideIsPreservedAndRestoredExactly()
    {
        $this->f->service(11, 1, 'Active', 1, '2027-01-31');
        $this->assertTrue($this->protect(1, 11)['ok']);
        $this->assertSame(array('status' => 1, 'date' => '0000-00-00'), $this->f->gw->override(11));
        $state = $this->f->store->getState(11);
        $this->assertSame(1, $state['original_override_status']);
        $this->assertSame('2027-01-31', $state['original_override_date']);

        $this->assertTrue($this->release(1, 11)['ok']);
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(11));
        $this->assertSame('restored', $this->stateOf(11));
    }

    public function testOriginallyDisabledOverrideIsRestoredToDisabled()
    {
        $this->f->service(12, 1, 'Active', 0);
        $this->protect(1, 12);
        $this->release(1, 12);
        $this->assertSame(0, $this->f->gw->override(12)['status']);
    }

    public function testProtectionIsReferenceCounted()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->assertTrue($this->protect(1, 10)['ok']);
        $this->assertTrue($this->protect(2, 10)['ok']);
        $this->assertCount(1, $this->f->gw->overrideWrites, 'joining must not write to the service again');

        $r = $this->release(1, 10);
        $this->assertTrue($r['ok']);
        $this->assertSame('released_kept', $r['code']);
        $this->assertSame(1, $this->f->gw->override(10)['status'], 'still protected for invoice 2');
        $this->assertSame('protected', $this->stateOf(10));
        $this->assertSame('released', $this->claimOf(1, 10));
        $this->assertSame('active', $this->claimOf(2, 10));

        $r = $this->release(2, 10);
        $this->assertSame('released_restored', $r['code']);
        $this->assertSame(0, $this->f->gw->override(10)['status']);
        $this->assertSame('restored', $this->stateOf(10));
        $this->assertCount(2, $this->f->gw->overrideWrites);
    }

    public function testOneInvoiceNeverRemovesProtectionNeededByAnother()
    {
        $this->f->service(10, 1, 'Active', 1, '2027-01-31');
        $this->protect(1, 10);
        $this->protect(2, 10);
        $this->protect(3, 10);
        $this->release(3, 10);
        $this->release(1, 10);
        $this->assertSame(array('status' => 1, 'date' => '0000-00-00'), $this->f->gw->override(10));
        $this->release(2, 10);
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
    }

    public function testReleaseIsIdempotent()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->protect(1, 10);
        $this->release(1, 10);
        $writes = count($this->f->gw->overrideWrites);
        $again = $this->release(1, 10);
        $this->assertTrue($again['ok']);
        $this->assertSame('nothing_to_release', $again['code']);
        $this->assertCount($writes, $this->f->gw->overrideWrites);
        $this->assertTrue($this->release(99, 10)['ok'], 'unknown pair is a no-op');
    }

    public function testProtectIsIdempotent()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->protect(1, 10);
        $again = $this->protect(1, 10);
        $this->assertTrue($again['ok']);
        $this->assertSame('already_protected', $again['code']);
        $this->assertCount(1, $this->f->gw->overrideWrites);
    }

    public function testServiceOfAnotherClientIsRejected()
    {
        $this->f->service(20, 2, 'Active', 0);
        $r = $this->protect(1, 20, 1);
        $this->assertFalse($r['ok']);
        $this->assertSame('service_ownership', $r['code']);
        $this->assertCount(0, $this->f->gw->overrideWrites);
        $this->assertNull($this->f->store->getState(20));
        $this->assertContains('security_denied', $this->f->store->actions(1));
    }

    public function testOnlyActiveOrPendingServicesAreEligible()
    {
        foreach (array('Suspended', 'Terminated', 'Cancelled', 'Fraud') as $i => $status) {
            $this->f->service(30 + $i, 1, $status);
            $r = $this->protect(1, 30 + $i);
            $this->assertFalse($r['ok'], $status);
            $this->assertSame('service_status', $r['code']);
        }
        $this->f->service(40, 1, 'Pending');
        $this->assertTrue($this->protect(1, 40)['ok']);
        $this->assertFalse($this->protect(1, 999)['ok'], 'missing service');
    }

    public function testApiFailureLeavesTheServiceUntouched()
    {
        $this->f->service(10, 1, 'Active', 1, '2027-01-31');
        $this->f->gw->overrideBehaviour = function () {
            return 'fail';
        };
        $r = $this->protect(1, 10);
        $this->assertFalse($r['ok']);
        $this->assertSame('apply_failed', $r['code']);
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
        $this->assertSame('restored', $this->stateOf(10));
        $this->assertSame('failed', $this->claimOf(1, 10));
        $this->assertCount(0, $this->f->store->listProtections(array('statuses' => array('active', 'pending'))));
    }

    public function testASilentNoOpIsDetectedByReadingTheServiceBack()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->f->gw->overrideBehaviour = function () {
            return 'noop';
        };
        $r = $this->protect(1, 10);
        $this->assertFalse($r['ok'], 'API said success but the service did not change');
        $this->assertSame('failed', $this->claimOf(1, 10));
        $this->assertSame(0, $this->f->gw->override(10)['status']);
    }

    public function testAGarbledDateIsRolledBackToTheExactOriginal()
    {
        $this->f->service(10, 1, 'Active', 1, '2027-01-31');
        $calls = 0;
        $this->f->gw->overrideBehaviour = function () use (&$calls) {
            return ++$calls === 1 ? 'garble' : 'ok';
        };
        $r = $this->protect(1, 10);
        $this->assertFalse($r['ok']);
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
        $this->assertSame('restored', $this->stateOf(10));
        $this->assertSame('failed', $this->claimOf(1, 10));
    }

    public function testAnExceptionFromTheApiIsHandled()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->f->gw->overrideBehaviour = function () {
            return 'throw';
        };
        $r = $this->protect(1, 10);
        $this->assertFalse($r['ok']);
        $this->assertSame('restored', $this->stateOf(10));
        $this->assertSame(0, $this->f->gw->override(10)['status']);
    }

    public function testFailedRollbackKeepsRecoveryInformationAndCanBeRetried()
    {
        $this->f->service(10, 1, 'Active', 1, '2027-01-31');
        $calls = 0;
        $this->f->gw->overrideBehaviour = function () use (&$calls) {
            return ++$calls === 1 ? 'garble' : 'fail';
        };
        $r = $this->protect(1, 10);
        $this->assertFalse($r['ok']);
        $state = $this->f->store->getState(10);
        $this->assertSame('error', $state['restoration_status']);
        $this->assertSame(1, $state['original_override_status'], 'original retained');
        $this->assertSame('2027-01-31', $state['original_override_date'], 'original retained');
        $this->assertContains('2027-01-31', $state['details']);
        $this->assertSame('failed', $this->claimOf(1, 10));
        $this->assertContains('restoration_failed', $this->f->store->actions());

        // A new protection is refused while the error is unresolved.
        $blocked = $this->protect(2, 10);
        $this->assertFalse($blocked['ok']);
        $this->assertSame('state_blocked', $blocked['code']);

        // The administrator fixes the cause and retries. The service now holds a value the module
        // did not expect (the garbled date), so a plain retry must NOT overwrite it blindly...
        $this->f->gw->overrideBehaviour = null;
        $retry = $this->f->hosting->retryRestore(10, 1);
        $this->assertFalse($retry['ok']);
        $this->assertSame('conflict', $this->stateOf(10));
        $this->assertSame('1970-01-01', $this->f->gw->override(10)['date'], 'not overwritten without an explicit decision');

        // ...an explicit "restore original settings" decision does.
        $forced = $this->f->hosting->forceRestore(10, 1);
        $this->assertTrue($forced['ok'], $forced['message']);
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
        $this->assertSame('restored', $this->stateOf(10));
        $this->assertFalse($this->f->hosting->retryRestore(10, 1)['ok'], 'not in error any more');
    }

    public function testManualChangeWhileProtectedIsNeverSilentlyOverwritten()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->protect(1, 10);
        // An administrator edits the native override while the addon protection is active.
        $this->f->gw->services[10]['overideautosuspend'] = 1;
        $this->f->gw->services[10]['overidesuspenduntil'] = '2028-05-05';
        $writes = count($this->f->gw->overrideWrites);

        $r = $this->release(1, 10);
        $this->assertFalse($r['ok']);
        $this->assertSame('restore_needs_review', $r['code']);
        $this->assertSame('conflict', $this->stateOf(10));
        $this->assertCount($writes, $this->f->gw->overrideWrites, 'no write on conflict');
        $this->assertSame('2028-05-05', $this->f->gw->override(10)['date']);
        $this->assertContains('configuration_conflict', $this->f->store->actions());
    }

    public function testConflictCanBeResolvedByForcingTheOriginal()
    {
        $this->f->service(10, 1, 'Active', 1, '2027-01-31');
        $this->protect(1, 10);
        $this->f->gw->services[10]['overidesuspenduntil'] = '2028-05-05';
        $this->release(1, 10);
        $this->assertSame('conflict', $this->stateOf(10));
        $r = $this->f->hosting->forceRestore(10, 1);
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
        $this->assertSame('restored', $this->stateOf(10));
    }

    public function testConflictCanBeResolvedByKeepingTheCurrentSettings()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->protect(1, 10);
        $this->protect(2, 10);
        $this->f->gw->services[10]['overidesuspenduntil'] = '2028-05-05';
        $this->release(1, 10);
        $this->release(2, 10);
        $this->assertSame('conflict', $this->stateOf(10));
        $this->assertTrue($this->f->hosting->acceptCurrent(10, 1)['ok']);
        $this->assertSame('2028-05-05', $this->f->gw->override(10)['date'], 'current settings untouched');
        $this->assertSame('restored', $this->stateOf(10));
        $this->assertFalse($this->f->hosting->acceptCurrent(10, 1)['ok'], 'second call is refused');
    }

    public function testJoiningDetectsAManualChange()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->protect(1, 10);
        $this->f->gw->services[10]['overidesuspenduntil'] = '2028-05-05';
        $r = $this->protect(2, 10);
        $this->assertFalse($r['ok']);
        $this->assertSame('conflict', $r['code']);
        $this->assertSame('failed', $this->claimOf(2, 10));
        $this->assertSame('conflict', $this->stateOf(10));
        $this->assertSame('2028-05-05', $this->f->gw->override(10)['date']);
    }

    public function testAProtectionStartedDuringAnApplyIsBlocked()
    {
        $this->f->service(10, 1, 'Active', 0);
        $inner = null;
        $this->f->gw->duringOverride = function () use (&$inner) {
            $this->f->gw->duringOverride = null;
            $inner = $this->protect(2, 10); // another request arrives mid-flight
        };
        $outer = $this->protect(1, 10);
        $this->assertTrue($outer['ok'], $outer['message']);
        $this->assertFalse($inner['ok']);
        $this->assertSame('state_blocked', $inner['code']);
        $this->assertCount(1, $this->f->gw->overrideWrites);

        $retry = $this->protect(2, 10);
        $this->assertTrue($retry['ok']);
        $this->assertSame('active', $this->claimOf(2, 10));
    }

    public function testAProtectionStartedDuringARestoreIsBlocked()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->protect(1, 10);
        $inner = null;
        $this->f->gw->duringOverride = function () use (&$inner) {
            $this->f->gw->duringOverride = null;
            $inner = $this->protect(2, 10);
        };
        $this->assertTrue($this->release(1, 10)['ok']);
        $this->assertFalse($inner['ok']);
        $this->assertSame('state_blocked', $inner['code']);
        $this->assertSame('restored', $this->stateOf(10));
        $this->assertSame(0, $this->f->gw->override(10)['status']);
        $this->assertTrue($this->protect(2, 10)['ok'], 'allowed again once the restore finished');
    }

    public function testALostInsertRaceFallsBackToJoiningTheWinner()
    {
        $store = new RacingStore();
        $f = new Fixture();
        $f->store = $store;
        $f->audit = new \MdBillingSuite\PauseReminders\AuditLogger($store, $f->gw);
        $f->hosting = new \MdBillingSuite\PauseReminders\HostingProtectionManager($store, $f->gw, $f->audit);
        $f->service(10, 1, 'Active', 0);
        $store->onLostRace = function (ArrayStore $s, $serviceId) use ($f) {
            // Another request applied protection first.
            $f->gw->services[$serviceId]['overideautosuspend'] = 1;
            $f->gw->services[$serviceId]['overidesuspenduntil'] = '0000-00-00';
            $s->states[$serviceId] = array(
                'service_id' => $serviceId, 'original_override_status' => 0, 'original_override_date' => '0000-00-00',
                'module_applied_override_status' => 1, 'module_applied_override_date' => '0000-00-00',
                'restoration_status' => 'protected', 'details' => null, 'created_at' => Support::now(), 'updated_at' => Support::now(),
            );
            $s->saveProtection(7, $serviceId, array('protection_status' => 'active'));
        };
        $r = $f->hosting->protect(1, 10, 1, 1);
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame('active', $store->getProtection(1, 10)['protection_status']);
        $this->assertSame(2, $store->countProtections(10, array('active')));
        $this->assertCount(0, $f->gw->overrideWrites, 'the loser must not write to the service');
        $this->assertSame(0, $store->getState(10)['original_override_status'], 'winner original untouched');
    }

    public function testCrashDuringApplyIsRolledBackByReconciliation()
    {
        $this->f->service(10, 1, 'Active', 1, '2027-01-31');
        // State left behind by a request that died after the API call but before verification.
        $this->f->store->insertState(10, array(
            'original_override_status' => 1, 'original_override_date' => '2027-01-31', 'restoration_status' => 'applying',
        ));
        $this->f->store->saveProtection(1, 10, array('protection_status' => 'pending'));
        $this->f->gw->services[10]['overidesuspenduntil'] = '0000-00-00';

        $this->f->advance(100);
        $this->f->hosting->reconcileStates();
        $this->assertSame('applying', $this->stateOf(10), 'a recent operation may still be running');

        $this->f->advance(700);
        $summary = $this->f->hosting->reconcileStates();
        $this->assertSame(1, $summary['rolled_back']);
        $this->assertSame('restored', $this->stateOf(10));
        $this->assertSame('failed', $this->claimOf(1, 10));
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
        $this->assertSame(0, $this->f->hosting->reconcileStates()['rolled_back'], 'idempotent');
    }

    public function testCrashDuringRestoreIsFinishedByReconciliation()
    {
        $this->f->service(10, 1, 'Active', 1, '0000-00-00');
        $this->f->store->insertState(10, array(
            'original_override_status' => 0, 'original_override_date' => '0000-00-00', 'restoration_status' => 'restoring',
        ));
        $this->f->advance(700);
        $this->f->hosting->reconcileStates();
        $this->assertSame('restored', $this->stateOf(10));
        $this->assertSame(0, $this->f->gw->override(10)['status']);
    }

    public function testStalePendingJoinIsPromotedOnlyWhenTheServiceIsReallyProtected()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->protect(1, 10);
        $this->f->store->saveProtection(2, 10, array('protection_status' => 'pending'));
        $this->f->advance(700);
        $s = $this->f->hosting->reconcileStates();
        $this->assertSame(1, $s['promoted']);
        $this->assertSame('active', $this->claimOf(2, 10));

        $this->f->store->saveProtection(3, 10, array('protection_status' => 'pending'));
        $this->f->gw->services[10]['overidesuspenduntil'] = '2030-01-01';
        $this->f->advance(700);
        $s = $this->f->hosting->reconcileStates();
        $this->assertSame(1, $s['failed']);
        $this->assertSame('failed', $this->claimOf(3, 10));
    }

    public function testFailedRestorationsAreRetriedAutomaticallyWithoutNoise()
    {
        $this->f->service(10, 1, 'Active', 1, '0000-00-00');
        $this->f->store->insertState(10, array(
            'original_override_status' => 0, 'original_override_date' => '0000-00-00', 'restoration_status' => 'error', 'details' => 'api down',
        ));
        $this->f->advance(3600);
        $this->f->hosting->reconcileStates();
        $this->assertSame('error', $this->stateOf(10), 'retry interval not reached');
        $this->assertCount(0, $this->f->gw->overrideWrites);

        $this->f->advance(7 * 3600);
        $this->f->hosting->reconcileStates();
        $this->assertSame('restored', $this->stateOf(10));
    }

    public function testPrepareForDeactivationRestoresEverythingItSafelyCan()
    {
        $this->f->service(10, 1, 'Active', 1, '2027-01-31');
        $this->f->service(11, 1, 'Active', 0);
        $this->f->service(12, 1, 'Active', 0);
        $this->protect(1, 10);
        $this->protect(2, 10);
        $this->protect(1, 11);
        $this->protect(3, 12);
        $this->f->gw->services[12]['overidesuspenduntil'] = '2029-09-09'; // manual change => conflict

        $result = $this->f->hosting->prepareForDeactivation(1);
        $this->assertSame(array('status' => 1, 'date' => '2027-01-31'), $this->f->gw->override(10));
        $this->assertSame(0, $this->f->gw->override(11)['status']);
        $this->assertCount(1, $result['unresolved']);
        $this->assertSame(12, (int) $result['unresolved'][0]['service_id']);
        $this->assertSame('2029-09-09', $this->f->gw->override(12)['date'], 'conflicting service left for review');
        $this->assertCount(0, $this->f->store->listProtections(array('statuses' => array('active', 'pending'))));
        $this->assertCount(1, $this->f->hosting->unresolvedStates(), 'history and recovery data retained');

        $this->f->hosting->acceptCurrent(12, 1);
        $this->assertCount(0, $this->f->hosting->prepareForDeactivation(1)['unresolved']);
    }

    public function testDeletedServiceDoesNotBreakRelease()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->protect(1, 10);
        unset($this->f->gw->services[10]);
        $r = $this->release(1, 10);
        $this->assertTrue($r['ok']);
        $this->assertSame('restored', $this->stateOf(10));
    }

    public function testASecondProtectionCycleCapturesAFreshOriginal()
    {
        $this->f->service(10, 1, 'Active', 0);
        $this->protect(1, 10);
        $this->release(1, 10);
        $this->f->gw->services[10]['overideautosuspend'] = 1;
        $this->f->gw->services[10]['overidesuspenduntil'] = '2029-01-01';
        $this->protect(2, 10);
        $this->assertSame('2029-01-01', $this->f->store->getState(10)['original_override_date']);
        $this->release(2, 10);
        $this->assertSame(array('status' => 1, 'date' => '2029-01-01'), $this->f->gw->override(10));
    }

    public function testAFailedTransactionRollsBackItsBookkeeping()
    {
        $this->f->service(10, 1, 'Active', 0);
        $store = $this->f->store;
        try {
            $store->transaction(function () use ($store) {
                $store->insertState(10, array('restoration_status' => 'applying'));
                throw new \RuntimeException('boom');
            });
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertNull($store->getState(10));
        }
    }
}
