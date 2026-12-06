<?php
/**
 * MD Pause Reminders - admin pages (Addons > MD Pause Reminders).
 *
 * The caller (pause_reminders_output) is responsible for verifying the admin
 * role access and the CSRF token BEFORE dispatch() is invoked for a POST.
 * All state changes require POST and re-validate every id server-side.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class AdminController
{
    const PER_PAGE = 25;
    const LOG_PER_PAGE = 50;

    private $reminders;
    private $hosting;
    private $store;
    private $gateway;
    private $modulelink;
    private $adminId;
    private $token;
    private $ageDays;

    public function __construct(
        ReminderManager $reminders,
        HostingProtectionManager $hosting,
        StoreInterface $store,
        GatewayInterface $gateway,
        string $modulelink,
        int $adminId,
        string $token,
        int $ageDays
    ) {
        $this->reminders = $reminders;
        $this->hosting = $hosting;
        $this->store = $store;
        $this->gateway = $gateway;
        $this->modulelink = $modulelink;
        $this->adminId = $adminId;
        $this->token = $token;
        $this->ageDays = $ageDays > 0 ? $ageDays : Support::DEFAULT_AGE_DAYS;
    }

    private function url(string $action, array $params = array()): string
    {
        $url = $this->modulelink . '&action=' . rawurlencode($action);
        foreach ($params as $key => $value) {
            $url .= '&' . rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
        }
        return $url;
    }

    /**
     * @param array $get  $_GET
     * @param array $post $_POST (only honoured when $isPost is true)
     */
    public function dispatch(array $get, array $post, bool $isPost): string
    {
        $action = isset($get['action']) ? (string) $get['action'] : 'dashboard';
        $invoiceId = isset($get['invoiceid']) ? (int) $get['invoiceid'] : 0;
        $flash = array();
        $submitted = array();

        if ($isPost && !empty($post['do'])) {
            list($action, $flash, $submitted) = $this->handlePost((string) $post['do'], $invoiceId, $post, $action);
        }

        switch ($action) {
            case 'invoice':
                $body = $this->pageInvoice($invoiceId);
                break;
            case 'resume':
                $body = $this->pageResume($invoiceId, $submitted);
                break;
            case 'history':
                $body = $this->pageHistory($invoiceId, isset($get['p']) ? (int) $get['p'] : 1);
                break;
            case 'hosting':
                $body = $this->pageHosting();
                break;
            default:
                $action = 'dashboard';
                $body = $this->pageDashboard($get);
        }
        return View::render('layout', array(
            'current' => $action,
            'flash' => $flash,
            'body' => $body,
            'url' => function ($a, array $p = array()) {
                return $this->url($a, $p);
            },
            'cssHref' => '../modules/addons/' . Support::MODULE . '/features/pause_reminders/assets/css/pause_reminders.css',
        ));
    }

    /* ------------------------------------------------------------------ */
    /* POST handling                                                       */
    /* ------------------------------------------------------------------ */

    /** @return array [nextAction, flash, submittedValues] */
    private function handlePost(string $do, int $invoiceId, array $post, string $action): array
    {
        $flash = array();
        $submitted = array();
        $serviceId = isset($post['service_id']) ? (int) $post['service_id'] : 0;

        switch ($do) {
            case 'save_settings':
                $result = $this->reminders->savePause($invoiceId, $this->adminId, array(
                    'pause' => !empty($post['pause']),
                    'hosting' => !empty($post['hosting']),
                    'hosting_form' => !empty($post['hosting_form']),
                    'services' => isset($post['services']) && is_array($post['services']) ? $post['services'] : array(),
                    'reason' => isset($post['reason']) ? (string) $post['reason'] : '',
                ));
                $flash = $this->flashFromResult($result);
                if (!empty($result['failures'])) {
                    foreach ($result['failures'] as $sid => $message) {
                        $flash['messages'][] = Lang::t('flash.service_failure', array('service' => (int) $sid, 'message' => $message));
                    }
                    $flash['type'] = 'warning';
                }
                return array('invoice', $flash, $submitted);

            case 'resume':
                $submitted = array(
                    'due_date' => isset($post['due_date']) ? (string) $post['due_date'] : '',
                    'send_email' => !empty($post['send_email']),
                    'hosting_mode' => isset($post['hosting_mode']) ? (string) $post['hosting_mode'] : 'date',
                    'hosting_date' => isset($post['hosting_date']) ? (string) $post['hosting_date'] : '',
                    'nonce' => isset($post['nonce']) ? (string) $post['nonce'] : '',
                );
                $result = $this->reminders->resume($invoiceId, $this->adminId, $submitted);
                $flash = $this->flashFromResult($result);
                if ($result['ok']) {
                    $email = $result['email'];
                    if ($email['status'] === 'sent') {
                        $flash['messages'][] = Lang::t('flash.email_sent');
                    } elseif ($email['status'] === 'failed') {
                        $flash['type'] = 'warning';
                        $flash['messages'][] = Lang::t('flash.email_failed', array('error' => $email['error']));
                    }
                    foreach ($result['hosting'] as $sid => $r) {
                        if (!$r['ok']) {
                            $flash['type'] = 'warning';
                            $flash['messages'][] = Lang::t('flash.service_failure', array('service' => (int) $sid, 'message' => $r['message']));
                        }
                    }
                    return array('invoice', $flash, array());
                }
                return array('resume', $flash, $submitted);

            case 'retry_email':
                $result = $this->reminders->retryEmail($invoiceId, $this->adminId, isset($post['nonce']) ? (string) $post['nonce'] : '');
                return array('invoice', $this->flashFromResult($result), $submitted);

            case 'release_hosting':
                // "All services" must be requested explicitly; a missing or invalid id never means "all".
                $target = isset($post['service_id']) && $post['service_id'] === 'all' ? null : $serviceId;
                $result = $this->reminders->releaseHosting($invoiceId, $target, $this->adminId);
                $next = isset($post['return']) && $post['return'] === 'dashboard' ? 'dashboard' : 'invoice';
                return array($next, $this->flashFromResult($result), $submitted);

            case 'clear_review':
                return array('invoice', $this->flashFromResult($this->reminders->clearReview($invoiceId, $this->adminId)), $submitted);

            case 'retry_restore':
            case 'force_restore':
            case 'accept_current':
                if ($serviceId <= 0 || $this->store->getState($serviceId) === null) {
                    return array('hosting', array('type' => 'danger', 'messages' => array(Lang::t('err.invalid_service'))), $submitted);
                }
                if ($do === 'retry_restore') {
                    $result = $this->hosting->retryRestore($serviceId, $this->adminId);
                } elseif ($do === 'force_restore') {
                    $result = $this->hosting->forceRestore($serviceId, $this->adminId);
                } else {
                    $result = $this->hosting->acceptCurrent($serviceId, $this->adminId);
                }
                return array('hosting', $this->flashFromResult($result), $submitted);

            case 'prepare_deactivation':
                $result = $this->hosting->prepareForDeactivation($this->adminId);
                $count = count($result['unresolved']);
                $flash = $count === 0
                    ? array('type' => 'success', 'messages' => array(Lang::t('flash.deactivation_ready')))
                    : array('type' => 'danger', 'messages' => array(Lang::t('flash.deactivation_blocked', array('count' => $count))));
                return array('hosting', $flash, $submitted);

            case 'reconcile':
                $summary = $this->reminders->reconcile();
                return array('dashboard', array(
                    'type' => 'success',
                    'messages' => array(Lang::t('flash.reconciled', array(
                        'cleaned' => $summary['cleaned'],
                        'flagged' => $summary['flagged'],
                        'released' => $summary['scheduled_releases'] + $summary['orphans'],
                    ))),
                ), $submitted);
        }
        return array($action, array('type' => 'danger', 'messages' => array(Lang::t('err.unknown_action'))), $submitted);
    }

    private function flashFromResult(array $result): array
    {
        return array(
            'type' => $result['ok'] ? 'success' : 'danger',
            'messages' => array($result['message']),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Pages                                                               */
    /* ------------------------------------------------------------------ */

    private function pageDashboard(array $get): string
    {
        $filter = isset($get['filter']) && in_array($get['filter'], Support::filters(), true) ? (string) $get['filter'] : 'all';
        $query = isset($get['q']) ? Support::truncate((string) $get['q'], 100) : '';
        $sort = isset($get['sort']) ? (string) $get['sort'] : 'invoice_id';
        $dir = isset($get['dir']) && $get['dir'] === 'asc' ? 'asc' : 'desc';
        $page = isset($get['p']) ? (int) $get['p'] : 1;

        $all = $this->reminders->dashboardRows();
        $summary = Support::summarize($all, $this->reminders->protectedServiceCount(), $this->reminders->stateIssueCount());

        $rows = array();
        foreach ($all as $row) {
            if (Support::rowMatchesFilter($row, $filter) && Support::rowMatchesSearch($row, $query)) {
                $rows[] = $row;
            }
        }
        $rows = Support::sortRows($rows, $sort, $dir);
        $pageData = Support::paginate($rows, $page, self::PER_PAGE);

        return View::render('dashboard', array(
            'summary' => $summary,
            'rows' => $pageData['rows'],
            'pagination' => $pageData,
            'filter' => $filter,
            'filters' => Support::filters(),
            'q' => $query,
            'sort' => $sort,
            'dir' => $dir,
            'ageDays' => $this->ageDays,
            'token' => $this->token,
            'modulelink' => $this->modulelink,
            'url' => function ($a, array $p = array()) {
                return $this->url($a, $p);
            },
        ));
    }

    private function pageInvoice(int $invoiceId): string
    {
        $invoice = $invoiceId > 0 ? $this->gateway->getInvoice($invoiceId) : null;
        if ($invoice === null) {
            return View::render('invoice', array('invoice' => null, 'invoiceId' => $invoiceId));
        }
        $record = $this->store->getRecord($invoiceId);
        $services = $this->reminders->eligibleServices($invoiceId);
        $settings = $this->gateway->getAutomationSettings();
        $today = Support::today();

        $adminIds = array();
        if ($record !== null) {
            $adminIds = array((int) $record['paused_by'], (int) $record['resumed_by']);
        }
        $names = $this->gateway->getAdminNames($adminIds);

        $warnings = array();
        foreach ($services as $row) {
            if ($row['protected_by_this']) {
                $svc = $this->gateway->getService($row['service_id']);
                $warnings[$row['service_id']] = $svc === null ? array() : Support::releaseWarnings($svc, $settings, $today);
            }
        }
        $nonce = null;
        if ($record !== null && $record['status'] === 'resumed' && in_array($record['email_status'], array('failed', 'sending'), true)) {
            $nonce = $this->reminders->issueNonce($invoiceId);
        }
        $clientNames = $this->gateway->getClients(array((int) $invoice['userid']));

        return View::render('invoice', array(
            'invoice' => $invoice,
            'invoiceId' => $invoiceId,
            'record' => $record,
            'services' => $services,
            'warnings' => $warnings,
            'hostingEnabled' => $this->reminders->hostingEnabled(),
            'canPause' => Support::canPause($invoice['status'], $invoice['balance']),
            'adminNames' => $names,
            'client' => isset($clientNames[(int) $invoice['userid']]) ? $clientNames[(int) $invoice['userid']] : null,
            'token' => $this->token,
            'nonce' => $nonce,
            'ageDays' => $this->ageDays,
            'today' => $today,
            'url' => function ($a, array $p = array()) {
                return $this->url($a, $p);
            },
        ));
    }

    private function pageResume(int $invoiceId, array $submitted): string
    {
        $invoice = $invoiceId > 0 ? $this->gateway->getInvoice($invoiceId) : null;
        $record = $invoice === null ? null : $this->store->getRecord($invoiceId);
        if ($invoice === null || $record === null || $record['status'] !== 'paused') {
            return View::render('resume', array(
                'invoice' => $invoice,
                'record' => $record,
                'invoiceId' => $invoiceId,
                'url' => function ($a, array $p = array()) {
                    return $this->url($a, $p);
                },
            ));
        }
        $today = Support::today();
        $dueDefault = isset($submitted['due_date']) && $submitted['due_date'] !== ''
            ? $submitted['due_date'] : Support::addDays($today, Support::DEFAULT_RESUME_DAYS);
        $parsedDue = Support::parseDate($dueDefault);
        $releaseDefault = isset($submitted['hosting_date']) && $submitted['hosting_date'] !== ''
            ? $submitted['hosting_date']
            : Support::addDays($parsedDue !== null ? $parsedDue : $today, Support::DEFAULT_HOSTING_RELEASE_DAYS);

        $settings = $this->gateway->getAutomationSettings();
        $claims = array();
        foreach ($this->reminders->eligibleServices($invoiceId) as $row) {
            if ($row['protected_by_this']) {
                $svc = $this->gateway->getService($row['service_id']);
                $row['warnings'] = $svc === null ? array() : Support::releaseWarnings($svc, $settings, $today);
                $claims[] = $row;
            }
        }
        $clients = $this->gateway->getClients(array((int) $invoice['userid']));

        return View::render('resume', array(
            'invoice' => $invoice,
            'invoiceId' => $invoiceId,
            'record' => $record,
            'client' => isset($clients[(int) $invoice['userid']]) ? $clients[(int) $invoice['userid']] : null,
            'claims' => $claims,
            'nonce' => $this->reminders->issueNonce($invoiceId),
            'dueDefault' => $dueDefault,
            'releaseDefault' => $releaseDefault,
            'sendEmail' => empty($submitted) ? true : !empty($submitted['send_email']),
            'hostingMode' => isset($submitted['hosting_mode']) ? $submitted['hosting_mode'] : 'date',
            'today' => $today,
            'token' => $this->token,
            'url' => function ($a, array $p = array()) {
                return $this->url($a, $p);
            },
        ));
    }

    private function pageHistory(int $invoiceId, int $page): string
    {
        $page = max(1, $page);
        $filter = $invoiceId > 0 ? array('invoice_id' => $invoiceId) : array();
        $logs = $this->store->listLogs($filter, self::LOG_PER_PAGE + 1, ($page - 1) * self::LOG_PER_PAGE);
        $hasMore = count($logs) > self::LOG_PER_PAGE;
        $logs = array_slice($logs, 0, self::LOG_PER_PAGE);
        return View::render('history', array(
            'logs' => $logs,
            'invoiceId' => $invoiceId,
            'page' => $page,
            'hasMore' => $hasMore,
            'url' => function ($a, array $p = array()) {
                return $this->url($a, $p);
            },
        ));
    }

    private function pageHosting(): string
    {
        $states = $this->store->listStates();
        usort($states, function ($a, $b) {
            $rank = array('error' => 0, 'conflict' => 0, 'applying' => 1, 'restoring' => 1, 'protected' => 2, 'restored' => 3);
            $ra = isset($rank[$a['restoration_status']]) ? $rank[$a['restoration_status']] : 9;
            $rb = isset($rank[$b['restoration_status']]) ? $rank[$b['restoration_status']] : 9;
            return $ra === $rb ? ((int) $b['service_id'] <=> (int) $a['service_id']) : $ra <=> $rb;
        });
        $states = array_slice($states, 0, 200);
        $items = array();
        foreach ($states as $state) {
            $serviceId = (int) $state['service_id'];
            $items[] = array(
                'state' => $state,
                'service' => $this->gateway->getService($serviceId),
                'claims' => $this->store->listProtections(array('service_id' => $serviceId)),
            );
        }
        return View::render('hosting', array(
            'items' => $items,
            'hostingEnabled' => $this->reminders->hostingEnabled(),
            'token' => $this->token,
            'url' => function ($a, array $p = array()) {
                return $this->url($a, $p);
            },
        ));
    }
}
