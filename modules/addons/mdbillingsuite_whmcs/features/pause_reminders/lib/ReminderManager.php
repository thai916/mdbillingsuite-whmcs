<?php
/**
 * MD Pause Reminders - invoice-level workflows: pause, resume, cleanup,
 * reconciliation and dashboard data.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class ReminderManager
{
    /** Seconds before a stuck "sending" email status may be retried. */
    const EMAIL_STALE_SECONDS = 300;

    private $store;
    private $gateway;
    private $hosting;
    private $audit;
    private $hostingEnabled;

    public function __construct(
        StoreInterface $store,
        GatewayInterface $gateway,
        HostingProtectionManager $hosting,
        AuditLogger $audit,
        bool $hostingEnabled
    ) {
        $this->store = $store;
        $this->gateway = $gateway;
        $this->hosting = $hosting;
        $this->audit = $audit;
        $this->hostingEnabled = $hostingEnabled;
    }

    private static function res(bool $ok, string $code, array $extra = array()): array
    {
        return array_merge(array(
            'ok' => $ok,
            'code' => $code,
            'message' => Lang::t(($ok ? 'ok.' : 'err.') . $code, $extra),
        ), $extra);
    }

    public function hostingEnabled(): bool
    {
        return $this->hostingEnabled;
    }

    /* ------------------------------------------------------------------ */
    /* Eligible hosting services                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Hosting services that can be reliably associated with the invoice.
     * Only invoice items of type "Hosting" whose relid is a service owned by the
     * invoice's client qualify. Nothing is inferred from descriptions or domains.
     */
    public function eligibleServices(int $invoiceId): array
    {
        $invoice = $this->gateway->getInvoice($invoiceId);
        if ($invoice === null) {
            return array();
        }
        $seen = array();
        $rows = array();
        foreach ($invoice['items'] as $item) {
            if ($item['type'] !== 'Hosting') {
                continue;
            }
            $serviceId = (int) $item['relid'];
            if ($serviceId <= 0 || isset($seen[$serviceId])) {
                continue;
            }
            $seen[$serviceId] = true;
            $service = $this->gateway->getService($serviceId);
            if ($service === null || (int) $service['userid'] !== (int) $invoice['userid']) {
                continue;
            }
            $own = $this->store->getProtection($invoiceId, $serviceId);
            $protectedByThis = $own !== null && in_array($own['protection_status'], array('active', 'pending'), true);
            $others = array();
            foreach ($this->store->listProtections(array('service_id' => $serviceId, 'statuses' => array('active', 'pending'))) as $p) {
                if ((int) $p['invoice_id'] !== $invoiceId) {
                    $others[] = (int) $p['invoice_id'];
                }
            }
            $state = $this->store->getState($serviceId);
            $stateStatus = $state === null ? null : $state['restoration_status'];

            $selectable = true;
            $reason = '';
            if (!in_array($service['domainstatus'], array('Active', 'Pending'), true)) {
                $selectable = false;
                $reason = 'service_status';
            } elseif (!$protectedByThis && in_array($stateStatus, array('applying', 'restoring', 'error', 'conflict'), true)) {
                $selectable = false;
                $reason = 'state_blocked';
            }
            $rows[] = array(
                'service_id' => $serviceId,
                'product' => $service['productname'],
                'domain' => $service['domain'],
                'status' => $service['domainstatus'],
                'nextduedate' => $service['nextduedate'],
                'override_status' => (int) $service['overideautosuspend'],
                'override_date' => Support::normalizeOverrideDate($service['overidesuspenduntil']),
                'selectable' => $selectable,
                'reason' => $reason,
                'protected_by_this' => $protectedByThis,
                'protected_by_others' => $others,
                'state' => $stateStatus,
            );
        }
        return $rows;
    }

    /** Active/pending service ids claimed by an invoice. */
    public function protectedServiceIds(int $invoiceId): array
    {
        $ids = array();
        foreach ($this->store->listProtections(array('invoice_id' => $invoiceId, 'statuses' => array('active', 'pending'))) as $row) {
            $ids[] = (int) $row['service_id'];
        }
        return $ids;
    }

    /* ------------------------------------------------------------------ */
    /* Pause / edit                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * @param array $input pause (bool), hosting (bool), hosting_form (bool: the
     *                     hosting section was rendered), services (int[]), reason
     */
    public function savePause(int $invoiceId, int $adminId, array $input): array
    {
        $invoice = $this->gateway->getInvoice($invoiceId);
        if ($invoice === null) {
            return self::res(false, 'invoice_not_found');
        }
        $record = $this->store->getRecord($invoiceId);
        $isPaused = $record !== null && $record['status'] === 'paused';
        $pauseRequested = !empty($input['pause']);
        $hostingForm = !empty($input['hosting_form']);
        $hostingRequested = !empty($input['hosting']);
        $reason = trim(Support::truncate(isset($input['reason']) ? $input['reason'] : '', 1000));

        if ((!$isPaused || $hostingRequested) && !Support::newOperationsAllowed()) {
            return self::res(false, 'feature_disabled');
        }
        if ($hostingRequested && !$this->hostingEnabled) {
            return self::res(false, 'hosting_disabled');
        }
        if (!$isPaused) {
            if (!$pauseRequested) {
                return self::res(false, $hostingRequested ? 'hosting_requires_pause' : 'nothing_to_save');
            }
            if (!Support::canPause($invoice['status'], $invoice['balance'])) {
                return self::res(false, 'cannot_pause', array('status' => $invoice['status']));
            }
        }

        // Validate the hosting selection against a fresh server-side eligibility check.
        $wanted = array();
        if ($hostingRequested) {
            $eligible = array();
            foreach ($this->eligibleServices($invoiceId) as $row) {
                $eligible[$row['service_id']] = $row;
            }
            $posted = array();
            if (isset($input['services']) && is_array($input['services'])) {
                foreach ($input['services'] as $value) {
                    $posted[(int) $value] = (int) $value;
                }
            }
            unset($posted[0]);
            if (empty($posted)) {
                return self::res(false, 'select_services');
            }
            foreach ($posted as $serviceId) {
                if (!isset($eligible[$serviceId])) {
                    $this->audit->event($invoiceId, $serviceId, $adminId, 'security_denied', 'Service is not an eligible hosting item of the invoice');
                    return self::res(false, 'invalid_service');
                }
                if (!$eligible[$serviceId]['selectable'] && !$eligible[$serviceId]['protected_by_this']) {
                    return self::res(false, 'service_not_selectable', array('service' => $serviceId));
                }
                $wanted[] = $serviceId;
            }
        }

        $now = Support::now();
        if (!$isPaused) {
            $due = Support::parseDate(substr((string) $invoice['duedate'], 0, 10));
            $this->store->saveRecord($invoiceId, array(
                'client_id' => (int) $invoice['userid'],
                'status' => 'paused',
                'reminders_paused' => 1,
                'original_due_date' => $due,
                'reason' => $reason,
                'paused_at' => $now,
                'paused_by' => $adminId,
                'completed_at' => null,
                'completed_reason' => null,
                'hosting_release_mode' => null,
                'hosting_release_date' => null,
                'email_status' => null,
                'email_error' => null,
                'resume_nonce' => null,
            ));
            $this->audit->significant($invoiceId, null, $adminId, 'reminders_paused', $reason);
        } elseif ($record['reason'] !== $reason) {
            $this->store->saveRecord($invoiceId, array('reason' => $reason));
            $this->audit->event($invoiceId, null, $adminId, 'pause_notes_updated', '');
        }

        $failures = array();
        if ($hostingForm && $this->hostingEnabled) {
            $current = $this->protectedServiceIds($invoiceId);
            foreach (array_diff($current, $wanted) as $serviceId) {
                $r = $this->hosting->release($invoiceId, $serviceId, $adminId, 'admin_edit');
                if (!$r['ok']) {
                    $failures[$serviceId] = $r['message'];
                }
            }
            foreach (array_diff($wanted, $current) as $serviceId) {
                $r = $this->hosting->protect($invoiceId, $serviceId, (int) $invoice['userid'], $adminId);
                if (!$r['ok']) {
                    $failures[$serviceId] = $r['message'];
                }
            }
        }
        if (!empty($failures)) {
            return self::res(true, 'saved_with_hosting_errors', array('failures' => $failures));
        }
        return self::res(true, 'saved');
    }

    /* ------------------------------------------------------------------ */
    /* Resume                                                              */
    /* ------------------------------------------------------------------ */

    /** Issue a one-time form token (duplicate-submission protection). */
    public function issueNonce(int $invoiceId): ?string
    {
        if ($this->store->getRecord($invoiceId) === null) {
            return null;
        }
        $nonce = bin2hex(random_bytes(16));
        $this->store->saveRecord($invoiceId, array('resume_nonce' => $nonce));
        return $nonce;
    }

    /**
     * @param array $input due_date, send_email (bool), hosting_mode
     *                     (immediate|date|paid), hosting_date, nonce
     */
    public function resume(int $invoiceId, int $adminId, array $input): array
    {
        $record = $this->store->getRecord($invoiceId);
        if ($record === null || $record['status'] !== 'paused') {
            return self::res(false, 'not_paused');
        }
        $invoice = $this->gateway->getInvoice($invoiceId);
        if ($invoice === null) {
            return self::res(false, 'invoice_not_found');
        }
        if (!Support::canPause($invoice['status'], $invoice['balance'])) {
            return self::res(false, 'invoice_not_open', array('status' => $invoice['status']));
        }
        $today = Support::today();
        $due = Support::validateFutureDate(isset($input['due_date']) ? $input['due_date'] : '', $today);
        if (!$due['ok']) {
            return self::res(false, $due['error'] === 'past' ? 'due_date_past' : 'due_date_invalid');
        }

        $activeServices = $this->protectedServiceIds($invoiceId);
        $mode = null;
        $releaseDate = null;
        if (!empty($activeServices)) {
            $mode = isset($input['hosting_mode']) ? (string) $input['hosting_mode'] : 'date';
            if (!in_array($mode, array('immediate', 'date', 'paid'), true)) {
                return self::res(false, 'hosting_mode_invalid');
            }
            if ($mode === 'date') {
                $rd = Support::validateFutureDate(isset($input['hosting_date']) ? $input['hosting_date'] : '', $today);
                if (!$rd['ok']) {
                    return self::res(false, $rd['error'] === 'past' ? 'release_date_past' : 'release_date_invalid');
                }
                $releaseDate = $rd['date'];
            }
        }

        // One-time token: a repeated submission stops here.
        if (!$this->store->consumeNonce($invoiceId, isset($input['nonce']) ? (string) $input['nonce'] : '')) {
            return self::res(false, 'duplicate_submit');
        }

        // 1) Due date through the documented API, then verify.
        $originalDue = Support::parseDate(substr((string) $invoice['duedate'], 0, 10));
        $write = $this->gateway->setInvoiceDueDate($invoiceId, $due['date']);
        $verified = $this->gateway->readInvoiceDueDate($invoiceId);
        if (!$write['ok'] || $verified !== $due['date']) {
            if ($verified !== null && $originalDue !== null && $verified !== $originalDue) {
                $this->gateway->setInvoiceDueDate($invoiceId, $originalDue); // compensating action
            }
            $error = $write['ok'] ? Lang::t('err.unexpected_due_date') : $write['error'];
            $this->audit->significant($invoiceId, null, $adminId, 'due_date_update_failed', Support::truncate($error, 300));
            return self::res(false, 'due_date_failed', array('error' => $error));
        }
        $this->audit->significant($invoiceId, null, $adminId, 'invoice_due_date_changed', ($originalDue === null ? '?' : $originalDue) . ' -> ' . $due['date']);

        // 2) Remove the pause. If this fails the invoice is still paused: undo the due date.
        try {
            $this->store->saveRecord($invoiceId, array(
                'status' => 'resumed',
                'reminders_paused' => 0,
                'resumed_due_date' => $due['date'],
                'resumed_at' => Support::now(),
                'resumed_by' => $adminId,
                'hosting_release_mode' => $mode,
                'hosting_release_date' => $releaseDate,
                'email_status' => null,
                'email_error' => null,
                'email_attempted_at' => null,
            ));
        } catch (\Throwable $e) {
            if ($originalDue !== null) {
                $this->gateway->setInvoiceDueDate($invoiceId, $originalDue);
            }
            $this->audit->event($invoiceId, null, $adminId, 'resume_failed', Support::truncate($e->getMessage(), 300));
            return self::res(false, 'resume_failed');
        }
        $this->audit->significant($invoiceId, null, $adminId, 'reminders_resumed', 'New due date ' . $due['date']);

        // 3) Hosting protection choice.
        $hostingResults = array();
        if ($mode === 'immediate') {
            $hostingResults = $this->hosting->releaseAllForInvoice($invoiceId, $adminId, 'resume_immediate');
        }

        // 4) Optional immediate reminder.
        $email = array('status' => 'skipped', 'error' => '');
        if (!empty($input['send_email'])) {
            $email = $this->sendReminder($invoiceId, $adminId);
        }
        return self::res(true, 'resumed', array(
            'email' => $email,
            'hosting' => $hostingResults,
            'due_date' => $due['date'],
        ));
    }

    private function sendReminder(int $invoiceId, ?int $adminId): array
    {
        $this->store->saveRecord($invoiceId, array(
            'email_status' => 'sending',
            'email_error' => null,
            'email_attempted_at' => Support::now(),
        ));
        try {
            $result = $this->gateway->sendInvoiceReminder($invoiceId);
        } catch (\Throwable $e) {
            $result = array('ok' => false, 'error' => $e->getMessage());
        }
        if ($result['ok']) {
            $this->store->saveRecord($invoiceId, array('email_status' => 'sent', 'email_error' => null));
            $this->audit->significant($invoiceId, null, $adminId, 'reminder_sent', 'Immediate payment reminder');
            return array('status' => 'sent', 'error' => '');
        }
        $error = Support::truncate((string) $result['error'], 250);
        $this->store->saveRecord($invoiceId, array('email_status' => 'failed', 'email_error' => $error));
        $this->audit->significant($invoiceId, null, $adminId, 'reminder_send_failed', $error);
        return array('status' => 'failed', 'error' => $error);
    }

    /** Safe retry of a failed (or abandoned) immediate reminder. */
    public function retryEmail(int $invoiceId, int $adminId, string $nonce): array
    {
        $record = $this->store->getRecord($invoiceId);
        if ($record === null || $record['status'] !== 'resumed') {
            return self::res(false, 'not_resumed');
        }
        $status = $record['email_status'];
        $retryable = $status === 'failed'
            || ($status === 'sending' && $this->emailStale($record['email_attempted_at']));
        if (!$retryable) {
            return self::res(false, $status === 'sent' ? 'email_already_sent' : 'email_not_retryable');
        }
        $invoice = $this->gateway->getInvoice($invoiceId);
        if ($invoice === null || !Support::canPause($invoice['status'], $invoice['balance'])) {
            return self::res(false, 'invoice_not_open', array('status' => $invoice === null ? '' : $invoice['status']));
        }
        if (!$this->store->consumeNonce($invoiceId, $nonce)) {
            return self::res(false, 'duplicate_submit');
        }
        $email = $this->sendReminder($invoiceId, $adminId);
        return $email['status'] === 'sent'
            ? self::res(true, 'email_sent', array('email' => $email))
            : self::res(false, 'email_failed', array('error' => $email['error'], 'email' => $email));
    }

    private function emailStale($attemptedAt): bool
    {
        if (!$attemptedAt) {
            return true;
        }
        $t = strtotime((string) $attemptedAt);
        return $t === false || (strtotime(Support::now()) - $t) >= self::EMAIL_STALE_SECONDS;
    }

    /* ------------------------------------------------------------------ */
    /* Hosting release (independent of the reminder pause)                 */
    /* ------------------------------------------------------------------ */

    public function releaseHosting(int $invoiceId, ?int $serviceId, int $adminId): array
    {
        if ($serviceId === null) {
            $results = $this->hosting->releaseAllForInvoice($invoiceId, $adminId, 'admin_release');
            foreach ($results as $r) {
                if (!$r['ok']) {
                    return self::res(false, 'release_needs_review');
                }
            }
            return self::res(true, 'released');
        }
        $claim = $this->store->getProtection($invoiceId, $serviceId);
        if ($claim === null) {
            $this->audit->event($invoiceId, $serviceId, $adminId, 'security_denied', 'Release for a service not claimed by this invoice');
            return self::res(false, 'invalid_service');
        }
        $r = $this->hosting->release($invoiceId, $serviceId, $adminId, 'admin_release');
        return $r['ok'] ? self::res(true, 'released') : self::res(false, 'release_needs_review');
    }

    /* ------------------------------------------------------------------ */
    /* Cleanup (paid / cancelled / refunded / deleted)                     */
    /* ------------------------------------------------------------------ */

    /**
     * Idempotent. Releases hosting claims, ends the pause and keeps the history.
     * Never called for partial payments.
     */
    public function cleanupInvoice(int $invoiceId, string $reason, ?int $adminId = null): array
    {
        $record = $this->store->getRecord($invoiceId);
        if ($record === null) {
            return array('changed' => false, 'released' => array());
        }
        $results = $this->hosting->releaseAllForInvoice($invoiceId, $adminId, 'invoice_' . $reason);
        $changed = !empty($results);
        $issue = false;
        foreach ($results as $r) {
            if (!$r['ok']) {
                $issue = true;
            }
        }
        if ($record['status'] !== 'completed') {
            $this->store->saveRecord($invoiceId, array(
                'status' => 'completed',
                'reminders_paused' => 0,
                'completed_at' => Support::now(),
                'completed_reason' => Support::truncate($reason, 32),
                'resume_nonce' => null,
            ));
            $this->audit->significant($invoiceId, null, $adminId, 'invoice_closed', 'Cleanup: ' . $reason);
            $changed = true;
        }
        if ($issue) {
            $this->store->saveRecord($invoiceId, array(
                'needs_review' => 1,
                'review_note' => Lang::t('review.restore_failed'),
            ));
        }
        return array('changed' => $changed, 'released' => $results);
    }

    public function flagForReview(int $invoiceId, string $note): void
    {
        $record = $this->store->getRecord($invoiceId);
        if ($record === null || $record['status'] === 'completed') {
            return;
        }
        $this->store->saveRecord($invoiceId, array('needs_review' => 1, 'review_note' => Support::truncate($note, 250)));
        $this->audit->eventOncePerDay($invoiceId, 'configuration_conflict', Support::truncate($note, 250));
    }

    public function clearReview(int $invoiceId, int $adminId): array
    {
        if ($this->store->getRecord($invoiceId) === null) {
            return self::res(false, 'invalid_invoice');
        }
        $this->store->saveRecord($invoiceId, array('needs_review' => 0, 'review_note' => null));
        $this->audit->event($invoiceId, null, $adminId, 'review_cleared', '');
        return self::res(true, 'review_cleared');
    }

    public function onInvoiceSplit(int $originalInvoiceId, int $newInvoiceId): void
    {
        $this->flagForReview($originalInvoiceId, Lang::t('review.split', array('new' => $newInvoiceId)));
    }

    public function onInvoiceReopened(int $invoiceId): void
    {
        $record = $this->store->getRecord($invoiceId);
        if ($record !== null && $record['status'] === 'completed') {
            $this->audit->eventOncePerDay($invoiceId, 'invoice_reopened', 'Previous protection not reactivated automatically');
        }
    }

    /* ------------------------------------------------------------------ */
    /* Reconciliation (daily cron hook)                                    */
    /* ------------------------------------------------------------------ */

    public function reconcile(): array
    {
        $summary = array('cleaned' => 0, 'flagged' => 0, 'scheduled_releases' => 0, 'orphans' => 0, 'states' => array());
        $today = Support::today();

        foreach ($this->store->listRecords(array('paused', 'resumed')) as $record) {
            $invoiceId = (int) $record['invoice_id'];
            $invoice = $this->gateway->getInvoice($invoiceId);
            if ($invoice === null) {
                // GetInvoice reports "Invoice ID Not Found" for deleted invoices.
                $this->cleanupInvoice($invoiceId, 'deleted');
                $summary['cleaned']++;
                continue;
            }
            if (Support::isClosedStatus($invoice['status'])) {
                $this->cleanupInvoice($invoiceId, strtolower($invoice['status']));
                $summary['cleaned']++;
                continue;
            }
            // Structural changes (merge/reassign/item changes) are flagged, never transferred.
            if ((int) $invoice['userid'] !== (int) $record['client_id']) {
                $this->flagForReview($invoiceId, Lang::t('review.client_changed'));
                $summary['flagged']++;
            }
            $itemServices = array();
            foreach ($invoice['items'] as $item) {
                if ($item['type'] === 'Hosting') {
                    $itemServices[(int) $item['relid']] = true;
                }
            }
            foreach ($this->protectedServiceIds($invoiceId) as $serviceId) {
                if (!isset($itemServices[$serviceId])) {
                    $this->flagForReview($invoiceId, Lang::t('review.item_removed', array('service' => $serviceId)));
                    $summary['flagged']++;
                }
            }
            if ($record['status'] === 'resumed'
                && $record['hosting_release_mode'] === 'date'
                && $record['hosting_release_date']
                && substr((string) $record['hosting_release_date'], 0, 10) <= $today
            ) {
                $results = $this->hosting->releaseAllForInvoice($invoiceId, null, 'scheduled_release');
                $this->store->saveRecord($invoiceId, array('hosting_release_mode' => 'done'));
                if (!empty($results)) {
                    $this->audit->significant($invoiceId, null, null, 'hosting_scheduled_release', count($results) . ' service(s)');
                    $summary['scheduled_releases']++;
                }
            }
        }

        // Claims whose invoice record is completed (or missing) must not stay active.
        foreach ($this->store->listProtections(array('statuses' => array('active', 'pending'))) as $claim) {
            $record = $this->store->getRecord((int) $claim['invoice_id']);
            if ($record === null || $record['status'] === 'completed') {
                $this->hosting->release((int) $claim['invoice_id'], (int) $claim['service_id'], null, 'orphan_cleanup');
                $summary['orphans']++;
            }
        }

        $summary['states'] = $this->hosting->reconcileStates();
        return $summary;
    }

    /* ------------------------------------------------------------------ */
    /* Dashboard data                                                      */
    /* ------------------------------------------------------------------ */

    public function dashboardRows(): array
    {
        $records = $this->store->listRecords();
        $clientIds = array();
        foreach ($records as $record) {
            $clientIds[] = (int) $record['client_id'];
        }
        $clients = $this->gateway->getClients($clientIds);

        $activeByInvoice = array();
        $issueByInvoice = array();
        $badStates = array();
        foreach ($this->store->listStates(array('error', 'conflict')) as $state) {
            $badStates[(int) $state['service_id']] = true;
        }
        foreach ($this->store->listProtections() as $claim) {
            $invoiceId = (int) $claim['invoice_id'];
            if (in_array($claim['protection_status'], array('active', 'pending'), true)) {
                $activeByInvoice[$invoiceId] = (isset($activeByInvoice[$invoiceId]) ? $activeByInvoice[$invoiceId] : 0) + 1;
            }
            if (isset($badStates[(int) $claim['service_id']]) || $claim['protection_status'] === 'failed') {
                $issueByInvoice[$invoiceId] = true;
            }
        }

        $today = Support::today();
        $rows = array();
        foreach ($records as $record) {
            $invoiceId = (int) $record['invoice_id'];
            $invoice = $record['status'] === 'completed' ? null : $this->gateway->getInvoice($invoiceId);
            $client = isset($clients[(int) $record['client_id']]) ? $clients[(int) $record['client_id']] : null;
            $total = $invoice === null ? 0.0 : $invoice['total'];
            $balance = $invoice === null ? 0.0 : $invoice['balance'];
            $rows[] = array(
                'invoice_id' => $invoiceId,
                'invoice_label' => $invoice === null ? (string) $invoiceId : $invoice['number'],
                'invoice_found' => $invoice !== null || $record['status'] === 'completed',
                'invoice_status' => $invoice === null ? '' : $invoice['status'],
                'client_id' => (int) $record['client_id'],
                'client_name' => $client === null ? '' : $client['name'],
                'currency_code' => $client === null ? '' : $client['currency_code'],
                'currency_prefix' => $client === null ? '' : $client['currency_prefix'],
                'currency_suffix' => $client === null ? '' : $client['currency_suffix'],
                'total' => $total,
                'paid' => $invoice === null ? 0.0 : $invoice['paid'],
                'balance' => $balance,
                'due_date' => $invoice === null ? '' : substr((string) $invoice['duedate'], 0, 10),
                'original_due_date' => (string) $record['original_due_date'],
                'paused_at' => (string) $record['paused_at'],
                'resumed_at' => $record['resumed_at'],
                'days_paused' => $record['status'] === 'paused' && $record['paused_at']
                    ? max(0, Support::daysBetween((string) $record['paused_at'], $today)) : 0,
                'status' => $record['status'],
                'reminders_paused' => (int) $record['reminders_paused'],
                'hosting_active' => isset($activeByInvoice[$invoiceId]) ? $activeByInvoice[$invoiceId] : 0,
                'hosting_issue' => isset($issueByInvoice[$invoiceId]),
                'hosting_release_mode' => $record['hosting_release_mode'],
                'hosting_release_date' => $record['hosting_release_date'],
                'reason' => (string) $record['reason'],
                'needs_review' => (int) $record['needs_review'],
                'review_note' => (string) $record['review_note'],
                'email_status' => $record['email_status'],
                'email_error' => $record['email_error'],
            );
        }
        return $rows;
    }

    /** Count of distinct services that currently hold an active protection. */
    public function protectedServiceCount(): int
    {
        $ids = array();
        foreach ($this->store->listProtections(array('statuses' => array('active'))) as $row) {
            $ids[(int) $row['service_id']] = true;
        }
        return count($ids);
    }

    public function stateIssueCount(): int
    {
        return count($this->store->listStates(array('error', 'conflict')));
    }
}
