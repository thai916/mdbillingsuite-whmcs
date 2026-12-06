<?php
/**
 * MD Pause Reminders - reference-counted protection of hosting services using
 * the native WHMCS "Override Auto-Suspend" setting (EXPERIMENTAL in v0.1).
 *
 * State machine of mod_md_pause_service_state.restoration_status:
 *
 *   (none)/restored --first protect--> applying --verified--> protected
 *   protected --last release--> restoring --verified--> restored
 *   applying/restoring/protected --failure--> error | conflict (needs admin review)
 *
 * Every write to the native service is verified by re-reading the service. The
 * original settings are saved BEFORE they are changed and are retained until a
 * verified restoration (or an explicit administrator decision).
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class HostingProtectionManager
{
    const S_APPLYING = 'applying';
    const S_PROTECTED = 'protected';
    const S_RESTORING = 'restoring';
    const S_RESTORED = 'restored';
    const S_ERROR = 'error';
    const S_CONFLICT = 'conflict';

    const P_PENDING = 'pending';
    const P_ACTIVE = 'active';
    const P_RELEASED = 'released';
    const P_FAILED = 'failed';

    /** Seconds after which an in-flight state is considered abandoned. */
    const STALE_SECONDS = 600;
    /** Seconds between automatic retries of a failed restoration. */
    const RETRY_SECONDS = 21600;

    private $store;
    private $gateway;
    private $audit;

    public function __construct(StoreInterface $store, GatewayInterface $gateway, AuditLogger $audit)
    {
        $this->store = $store;
        $this->gateway = $gateway;
        $this->audit = $audit;
    }

    private static function res(bool $ok, string $code, array $extra = array()): array
    {
        return array_merge(array(
            'ok' => $ok,
            'code' => $code,
            'message' => Lang::t(($ok ? 'ok.' : 'err.') . $code, $extra),
        ), $extra);
    }

    private static function stale(?string $timestamp, int $seconds): bool
    {
        if ($timestamp === null || $timestamp === '') {
            return true;
        }
        $t = strtotime($timestamp);
        $now = strtotime(Support::now());
        return $t === false || ($now - $t) >= $seconds;
    }

    /* ------------------------------------------------------------------ */
    /* Protect                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Start (or join) protection of a service on behalf of an invoice.
     * Idempotent: protecting an already-protected pair succeeds without changes.
     */
    public function protect(int $invoiceId, int $serviceId, int $clientId, int $adminId): array
    {
        $service = $this->gateway->getService($serviceId);
        if ($service === null) {
            return self::res(false, 'service_not_found');
        }
        if ((int) $service['userid'] !== $clientId) {
            $this->audit->event($invoiceId, $serviceId, $adminId, 'security_denied', 'Service does not belong to the invoice client');
            return self::res(false, 'service_ownership');
        }
        if (!in_array($service['domainstatus'], array('Active', 'Pending'), true)) {
            return self::res(false, 'service_status', array('status' => $service['domainstatus']));
        }
        $existing = $this->store->getProtection($invoiceId, $serviceId);
        if ($existing !== null && $existing['protection_status'] === self::P_ACTIVE) {
            return self::res(true, 'already_protected');
        }

        $plan = null;
        for ($attempt = 0; $attempt < 2 && $plan === null; $attempt++) {
            $plan = $this->store->transaction(function () use ($invoiceId, $serviceId, $adminId) {
                $state = $this->store->getState($serviceId, true);
                $live = $this->gateway->getService($serviceId);
                if ($live === null) {
                    return array('mode' => 'missing');
                }
                $pending = array(
                    'protection_status' => self::P_PENDING,
                    'protected_at' => null,
                    'protected_by' => $adminId,
                    'released_at' => null,
                    'released_by' => null,
                    'release_reason' => null,
                    'last_error' => null,
                );
                if ($state === null || $state['restoration_status'] === self::S_RESTORED) {
                    // First protection: capture the original native settings BEFORE changing them.
                    $original = Support::overrideOf($live);
                    $fields = array(
                        'original_override_status' => $original['status'],
                        'original_override_date' => $original['date'],
                        'module_applied_override_status' => 1,
                        'module_applied_override_date' => Support::INDEFINITE,
                        'restoration_status' => self::S_APPLYING,
                        'details' => null,
                    );
                    if ($state === null) {
                        if (!$this->store->insertState($serviceId, $fields)) {
                            return null; // lost an insert race; retry as "join/blocked"
                        }
                    } else {
                        $this->store->updateState($serviceId, $fields);
                    }
                    $this->store->saveProtection($invoiceId, $serviceId, $pending);
                    return array('mode' => 'first');
                }
                if ($state['restoration_status'] === self::S_PROTECTED) {
                    $this->store->saveProtection($invoiceId, $serviceId, $pending);
                    return array('mode' => 'join');
                }
                return array('mode' => 'blocked', 'status' => $state['restoration_status']);
            });
        }
        if ($plan === null) {
            return self::res(false, 'busy');
        }
        if ($plan['mode'] === 'missing') {
            return self::res(false, 'service_not_found');
        }
        if ($plan['mode'] === 'blocked') {
            return self::res(false, 'state_blocked', array('status' => $plan['status']));
        }
        if ($plan['mode'] === 'join') {
            return $this->finishJoin($invoiceId, $serviceId, $adminId);
        }
        return $this->applyFirst($invoiceId, $serviceId, $adminId);
    }

    private function applyFirst(int $invoiceId, int $serviceId, int $adminId): array
    {
        $error = '';
        try {
            $write = $this->gateway->setServiceOverride($serviceId, true, Support::INDEFINITE);
            $live = $this->gateway->getService($serviceId);
            if ($write['ok'] && $live !== null && Support::isIndefinite(Support::overrideOf($live))) {
                $stateOk = $this->store->casState($serviceId, array(self::S_APPLYING), array(
                    'restoration_status' => self::S_PROTECTED,
                    'details' => null,
                ));
                if ($stateOk) {
                    $this->store->casProtection($invoiceId, $serviceId, array(self::P_PENDING), array(
                        'protection_status' => self::P_ACTIVE,
                        'protected_at' => Support::now(),
                    ));
                    $this->audit->significant($invoiceId, $serviceId, $adminId, 'hosting_protection_enabled', 'Native auto-suspend override applied');
                    return self::res(true, 'protected');
                }
                // The state was changed underneath us (e.g. reconciliation). Leave recovery to reconcile().
                return self::res(false, 'state_changed');
            }
            $error = $write['ok'] ? Lang::t('err.unexpected_state_after_write') : (string) $write['error'];
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        // Failure: roll the native setting back to the saved original and verify.
        $rollback = $this->runRestore($serviceId, $adminId, true, 'apply_failed');
        $this->store->casProtection($invoiceId, $serviceId, array(self::P_PENDING), array(
            'protection_status' => self::P_FAILED,
            'last_error' => Support::truncate($error, 250),
        ));
        $this->audit->significant($invoiceId, $serviceId, $adminId, 'hosting_protection_failed', Support::truncate($error, 300));
        return self::res(false, 'apply_failed', array(
            'error' => $error,
            'rollback' => $rollback['status'],
        ));
    }

    private function finishJoin(int $invoiceId, int $serviceId, int $adminId): array
    {
        $live = $this->gateway->getService($serviceId);
        if ($live === null || !Support::isIndefinite(Support::overrideOf($live))) {
            // The administrator changed the native override while protection was active.
            $this->raiseConflict($serviceId, $live, $invoiceId, $adminId);
            $this->store->casProtection($invoiceId, $serviceId, array(self::P_PENDING), array(
                'protection_status' => self::P_FAILED,
                'last_error' => 'Native override changed while protected',
            ));
            return self::res(false, 'conflict');
        }
        $this->store->casProtection($invoiceId, $serviceId, array(self::P_PENDING), array(
            'protection_status' => self::P_ACTIVE,
            'protected_at' => Support::now(),
        ));
        $this->audit->significant($invoiceId, $serviceId, $adminId, 'hosting_protection_enabled', 'Joined existing protection');
        return self::res(true, 'protected');
    }

    private function raiseConflict(int $serviceId, ?array $live, ?int $invoiceId, ?int $adminId): void
    {
        $detail = $live === null
            ? 'Service no longer exists'
            : json_encode(array('current' => Support::overrideOf($live)));
        $this->store->casState($serviceId, array(self::S_PROTECTED, self::S_APPLYING, self::S_RESTORING), array(
            'restoration_status' => self::S_CONFLICT,
            'details' => Support::truncate((string) $detail, 1000),
        ));
        $this->audit->significant($invoiceId, $serviceId, $adminId, 'configuration_conflict', Support::truncate((string) $detail, 300));
    }

    /* ------------------------------------------------------------------ */
    /* Release                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Release this invoice's claim on a service. The native settings are only
     * restored when no other active/pending claim remains. Idempotent.
     */
    public function release(int $invoiceId, int $serviceId, ?int $adminId, string $reason): array
    {
        $plan = $this->store->transaction(function () use ($invoiceId, $serviceId, $adminId, $reason) {
            $changed = $this->store->casProtection($invoiceId, $serviceId, array(self::P_ACTIVE, self::P_PENDING), array(
                'protection_status' => self::P_RELEASED,
                'released_at' => Support::now(),
                'released_by' => $adminId,
                'release_reason' => Support::truncate($reason, 64),
            ));
            if (!$changed) {
                return 'noop';
            }
            if ($this->store->countProtections($serviceId, array(self::P_ACTIVE, self::P_PENDING)) > 0) {
                return 'kept';
            }
            $state = $this->store->getState($serviceId, true);
            if ($state === null) {
                return 'nothing';
            }
            if (in_array($state['restoration_status'], array(self::S_PROTECTED, self::S_APPLYING), true)) {
                $this->store->casState($serviceId, array($state['restoration_status']), array(
                    'restoration_status' => self::S_RESTORING,
                ));
                return 'restore';
            }
            return 'nothing'; // restoring / error / conflict / restored: left as-is
        });

        if ($plan === 'noop') {
            return self::res(true, 'nothing_to_release');
        }
        $this->audit->significant($invoiceId, $serviceId, $adminId, 'hosting_protection_released', $reason);
        if ($plan === 'kept') {
            return self::res(true, 'released_kept');
        }
        if ($plan === 'restore') {
            $result = $this->runRestore($serviceId, $adminId, false, $reason);
            if ($result['status'] === self::S_RESTORED) {
                return self::res(true, 'released_restored');
            }
            return self::res(false, 'restore_needs_review', array('status' => $result['status']));
        }
        $state = $this->store->getState($serviceId);
        if ($state !== null && in_array($state['restoration_status'], array(self::S_ERROR, self::S_CONFLICT), true)) {
            return self::res(false, 'restore_needs_review', array('status' => $state['restoration_status']));
        }
        return self::res(true, 'released_kept');
    }

    /** Release every active/pending claim held by an invoice. Returns per-service results. */
    public function releaseAllForInvoice(int $invoiceId, ?int $adminId, string $reason): array
    {
        $results = array();
        foreach ($this->store->listProtections(array(
            'invoice_id' => $invoiceId,
            'statuses' => array(self::P_ACTIVE, self::P_PENDING),
        )) as $row) {
            $results[(int) $row['service_id']] = $this->release($invoiceId, (int) $row['service_id'], $adminId, $reason);
        }
        return $results;
    }

    /* ------------------------------------------------------------------ */
    /* Restoration                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Put the saved original settings back and verify them.
     *
     * @param bool $force overwrite even when the live value is neither the
     *                    original nor the module-applied value (only used for an
     *                    immediate rollback or an explicit admin decision)
     * @return array ['status' => restored|error|conflict]
     */
    public function runRestore(int $serviceId, ?int $adminId, bool $force, string $reason): array
    {
        $state = $this->store->getState($serviceId);
        if ($state === null) {
            return array('status' => self::S_RESTORED);
        }
        $original = array(
            'status' => (int) $state['original_override_status'],
            'date' => Support::normalizeOverrideDate($state['original_override_date']),
        );
        $applied = array(
            'status' => (int) $state['module_applied_override_status'],
            'date' => Support::normalizeOverrideDate($state['module_applied_override_date']),
        );
        try {
            $live = $this->gateway->getService($serviceId);
            if ($live === null) {
                $this->store->updateState($serviceId, array('restoration_status' => self::S_RESTORED, 'details' => 'Service no longer exists'));
                $this->audit->event(null, $serviceId, $adminId, 'service_settings_restored', 'Service no longer exists');
                return array('status' => self::S_RESTORED);
            }
            $current = Support::overrideOf($live);
            if (Support::overrideEquals($current, $original)) {
                $this->store->updateState($serviceId, array('restoration_status' => self::S_RESTORED, 'details' => null));
                $this->audit->significant(null, $serviceId, $adminId, 'service_settings_restored', 'Already at original settings (' . $reason . ')');
                return array('status' => self::S_RESTORED);
            }
            if (!$force && !Support::overrideEquals($current, $applied)) {
                $this->raiseConflict($serviceId, $live, null, $adminId);
                return array('status' => self::S_CONFLICT);
            }
            $write = $this->gateway->setServiceOverride($serviceId, (bool) $original['status'], $original['date']);
            $after = $this->gateway->getService($serviceId);
            if ($write['ok'] && $after !== null && Support::overrideEquals(Support::overrideOf($after), $original)) {
                $this->store->updateState($serviceId, array('restoration_status' => self::S_RESTORED, 'details' => null));
                $this->audit->significant(null, $serviceId, $adminId, 'service_settings_restored', 'Original override restored (' . $reason . ')');
                return array('status' => self::S_RESTORED);
            }
            $error = $write['ok'] ? Lang::t('err.unexpected_state_after_write') : (string) $write['error'];
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        $this->store->updateState($serviceId, array(
            'restoration_status' => self::S_ERROR,
            'details' => Support::truncate(
                $error . ' | original: ' . $original['status'] . ' / ' . $original['date'],
                1000
            ),
        ));
        $this->audit->significant(null, $serviceId, $adminId, 'restoration_failed', Support::truncate($error, 300));
        return array('status' => self::S_ERROR, 'error' => $error);
    }

    /** Administrator action: retry a failed restoration. */
    public function retryRestore(int $serviceId, ?int $adminId): array
    {
        if (!$this->store->casState($serviceId, array(self::S_ERROR), array('restoration_status' => self::S_RESTORING))) {
            return self::res(false, 'not_in_error');
        }
        $r = $this->runRestore($serviceId, $adminId, false, 'retry');
        return $r['status'] === self::S_RESTORED ? self::res(true, 'restored') : self::res(false, 'restore_needs_review', array('status' => $r['status']));
    }

    /** Administrator action: overwrite the native override with the saved original. */
    public function forceRestore(int $serviceId, ?int $adminId): array
    {
        if (!$this->store->casState($serviceId, array(self::S_CONFLICT, self::S_ERROR), array('restoration_status' => self::S_RESTORING))) {
            return self::res(false, 'not_in_conflict');
        }
        $this->releaseRemainingClaims($serviceId, $adminId, 'forced_restore');
        $r = $this->runRestore($serviceId, $adminId, true, 'forced');
        return $r['status'] === self::S_RESTORED ? self::res(true, 'restored') : self::res(false, 'restore_needs_review', array('status' => $r['status']));
    }

    /** Administrator action: keep whatever is configured natively and close the record. */
    public function acceptCurrent(int $serviceId, ?int $adminId): array
    {
        if (!$this->store->casState($serviceId, array(self::S_CONFLICT, self::S_ERROR), array(
            'restoration_status' => self::S_RESTORED,
            'details' => 'Accepted current native settings by administrator',
        ))) {
            return self::res(false, 'not_in_conflict');
        }
        $this->releaseRemainingClaims($serviceId, $adminId, 'accepted_current');
        $this->audit->significant(null, $serviceId, $adminId, 'conflict_accepted', 'Native settings left unchanged');
        return self::res(true, 'accepted');
    }

    private function releaseRemainingClaims(int $serviceId, ?int $adminId, string $reason): void
    {
        foreach ($this->store->listProtections(array(
            'service_id' => $serviceId,
            'statuses' => array(self::P_ACTIVE, self::P_PENDING),
        )) as $row) {
            $this->store->casProtection((int) $row['invoice_id'], $serviceId, array(self::P_ACTIVE, self::P_PENDING), array(
                'protection_status' => self::P_RELEASED,
                'released_at' => Support::now(),
                'released_by' => $adminId,
                'release_reason' => $reason,
            ));
        }
    }

    /* ------------------------------------------------------------------ */
    /* Reconciliation and deactivation                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Repair abandoned operations (crash/timeouts) and retry failed restores.
     * Quiet when nothing needs doing.
     *
     * @return array counters
     */
    public function reconcileStates(): array
    {
        $summary = array('rolled_back' => 0, 'restore_retried' => 0, 'promoted' => 0, 'failed' => 0);

        foreach ($this->store->listStates(array(self::S_APPLYING)) as $state) {
            if (!self::stale($state['updated_at'], self::STALE_SECONDS)) {
                continue;
            }
            $serviceId = (int) $state['service_id'];
            $this->store->transaction(function () use ($serviceId) {
                foreach ($this->store->listProtections(array('service_id' => $serviceId, 'statuses' => array(self::P_PENDING))) as $row) {
                    $this->store->casProtection((int) $row['invoice_id'], $serviceId, array(self::P_PENDING), array(
                        'protection_status' => self::P_FAILED,
                        'last_error' => 'Abandoned operation rolled back',
                    ));
                }
            });
            $this->runRestore($serviceId, null, true, 'stale_apply');
            $summary['rolled_back']++;
        }

        foreach ($this->store->listStates(array(self::S_RESTORING)) as $state) {
            if (self::stale($state['updated_at'], self::STALE_SECONDS)) {
                $this->runRestore((int) $state['service_id'], null, false, 'stale_restore');
                $summary['restore_retried']++;
            }
        }

        foreach ($this->store->listStates(array(self::S_ERROR)) as $state) {
            if (self::stale($state['updated_at'], self::RETRY_SECONDS)) {
                $serviceId = (int) $state['service_id'];
                if ($this->store->casState($serviceId, array(self::S_ERROR), array('restoration_status' => self::S_RESTORING))) {
                    $this->runRestore($serviceId, null, false, 'auto_retry');
                    $summary['restore_retried']++;
                }
            }
        }

        // Stale "pending" claims on an already-protected service (crash while joining).
        foreach ($this->store->listProtections(array('statuses' => array(self::P_PENDING))) as $row) {
            if (!self::stale($row['updated_at'], self::STALE_SECONDS)) {
                continue;
            }
            $serviceId = (int) $row['service_id'];
            $state = $this->store->getState($serviceId);
            $live = $this->gateway->getService($serviceId);
            $good = $state !== null && $state['restoration_status'] === self::S_PROTECTED
                && $live !== null && Support::isIndefinite(Support::overrideOf($live));
            if ($good) {
                $this->store->casProtection((int) $row['invoice_id'], $serviceId, array(self::P_PENDING), array(
                    'protection_status' => self::P_ACTIVE,
                    'protected_at' => Support::now(),
                ));
                $summary['promoted']++;
            } else {
                $this->store->casProtection((int) $row['invoice_id'], $serviceId, array(self::P_PENDING), array(
                    'protection_status' => self::P_FAILED,
                    'last_error' => 'Abandoned operation',
                ));
                $summary['failed']++;
            }
        }
        return $summary;
    }

    /** States that still hold, or may still hold, a module-applied override. */
    public function unresolvedStates(): array
    {
        return $this->store->listStates(array(
            self::S_APPLYING, self::S_PROTECTED, self::S_RESTORING, self::S_ERROR, self::S_CONFLICT,
        ));
    }

    /**
     * Release everything and restore all services. Used by the "Prepare for
     * Deactivation" page and by the deactivation lifecycle function.
     *
     * @return array ['unresolved' => list of state rows still needing review]
     */
    public function prepareForDeactivation(?int $adminId): array
    {
        foreach ($this->store->listProtections(array('statuses' => array(self::P_ACTIVE, self::P_PENDING))) as $row) {
            $this->release((int) $row['invoice_id'], (int) $row['service_id'], $adminId, 'deactivation');
        }
        foreach ($this->store->listStates(array(self::S_PROTECTED, self::S_APPLYING, self::S_RESTORING)) as $state) {
            $serviceId = (int) $state['service_id'];
            $this->store->casState($serviceId, array($state['restoration_status']), array('restoration_status' => self::S_RESTORING));
            $this->runRestore($serviceId, $adminId, false, 'deactivation');
        }
        $unresolved = $this->unresolvedStates();
        $this->audit->significant(null, null, $adminId, 'deactivation_prepared', count($unresolved) . ' unresolved');
        return array('unresolved' => $unresolved);
    }
}
