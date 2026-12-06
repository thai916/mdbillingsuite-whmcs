<?php
/**
 * MD Pause Reminders - pure helper functions (no WHMCS dependencies).
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class Support
{
    const MODULE = 'mdbillingsuite_whmcs';
    const FEATURE = 'pause_reminders';
    const VERSION = '0.1';
    /** Native WHMCS representation of "no expiry" for Override Auto-Suspend. */
    const INDEFINITE = '0000-00-00';
    const DEFAULT_RESUME_DAYS = 7;
    const DEFAULT_HOSTING_RELEASE_DAYS = 7;
    const DEFAULT_AGE_DAYS = 45;

    private static $nowOverride = null;
    private static $newOperationsAllowed = true;

    /** MD Billing Suite: when the feature is not 'enabled', no new pauses/protections may start (existing ones keep being managed). */
    public static function setNewOperationsAllowed(bool $allowed)
    {
        self::$newOperationsAllowed = $allowed;
    }

    public static function newOperationsAllowed(): bool
    {
        return self::$newOperationsAllowed;
    }

    /* ------------------------------------------------------------------ */
    /* Clock                                                               */
    /* ------------------------------------------------------------------ */

    /** For tests only: freeze the clock ('Y-m-d H:i:s') or pass null to unfreeze. */
    public static function setNow($datetime)
    {
        self::$nowOverride = $datetime;
    }

    public static function now(): string
    {
        return self::$nowOverride !== null ? self::$nowOverride : date('Y-m-d H:i:s');
    }

    public static function today(): string
    {
        return substr(self::now(), 0, 10);
    }

    /* ------------------------------------------------------------------ */
    /* Escaping / small utilities                                          */
    /* ------------------------------------------------------------------ */

    public static function h($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    public static function truncate($value, int $max): string
    {
        $value = (string) $value;
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max, 'UTF-8');
        }
        return substr($value, 0, $max);
    }

    public static function money($amount, $prefix = '', $suffix = ''): string
    {
        return $prefix . number_format((float) $amount, 2, '.', ',') . $suffix;
    }

    /* ------------------------------------------------------------------ */
    /* Dates                                                               */
    /* ------------------------------------------------------------------ */

    /** Strict Y-m-d parser. Returns the normalised date or null. */
    public static function parseDate($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $d = \DateTime::createFromFormat('!Y-m-d', $value);
        $errors = \DateTime::getLastErrors();
        if (!$d || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        return $d->format('Y-m-d') === $value ? $value : null;
    }

    public static function addDays(string $date, int $days): string
    {
        $d = \DateTime::createFromFormat('!Y-m-d', $date);
        $d->modify(($days >= 0 ? '+' : '') . $days . ' days');
        return $d->format('Y-m-d');
    }

    /** Whole days from $from to $to (negative when $to is earlier). */
    public static function daysBetween(string $from, string $to): int
    {
        $a = \DateTime::createFromFormat('!Y-m-d', substr($from, 0, 10));
        $b = \DateTime::createFromFormat('!Y-m-d', substr($to, 0, 10));
        if (!$a || !$b) {
            return 0;
        }
        return (int) $a->diff($b)->format('%r%a');
    }

    /**
     * Validate a date that must be today or later.
     *
     * @return array ['ok' => bool, 'date' => string|null, 'error' => string|null]
     */
    public static function validateFutureDate($value, string $today): array
    {
        $date = self::parseDate($value);
        if ($date === null) {
            return ['ok' => false, 'date' => null, 'error' => 'invalid'];
        }
        if ($date < $today) {
            return ['ok' => false, 'date' => $date, 'error' => 'past'];
        }
        return ['ok' => true, 'date' => $date, 'error' => null];
    }

    /* ------------------------------------------------------------------ */
    /* Email template allowlist                                            */
    /* ------------------------------------------------------------------ */

    /** Exact WHMCS default template names for payment reminders. */
    public static function builtInTemplates(): array
    {
        return array(
            'Invoice Payment Reminder',
            'First Invoice Overdue Notice',
            'Second Invoice Overdue Notice',
            'Third Invoice Overdue Notice',
        );
    }

    /** Parse the "additional templates" setting: one exact name per line. */
    public static function parseTemplateList($text): array
    {
        $out = array();
        foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
            $line = trim($line);
            if ($line === '' || strlen($line) > 120) {
                continue;
            }
            $out[$line] = true;
        }
        return array_keys($out);
    }

    public static function isBuiltInTemplate($name): bool
    {
        return is_string($name) && in_array($name, self::builtInTemplates(), true);
    }

    /** Exact, case-sensitive match against built-ins plus validated extras. */
    public static function templateMatches($name, array $extra): bool
    {
        if (!is_string($name) || $name === '') {
            return false;
        }
        return in_array($name, self::builtInTemplates(), true) || in_array($name, $extra, true);
    }

    /* ------------------------------------------------------------------ */
    /* Native Override Auto-Suspend state                                  */
    /* ------------------------------------------------------------------ */

    /** Normalise a stored override date ('', null, zero dates => '0000-00-00'). */
    public static function normalizeOverrideDate($value): string
    {
        if ($value === null) {
            return self::INDEFINITE;
        }
        $value = trim((string) $value);
        if ($value === '' || strpos($value, '0000-00-00') === 0) {
            return self::INDEFINITE;
        }
        $date = self::parseDate(substr($value, 0, 10));
        return $date !== null ? $date : $value;
    }

    public static function overrideOf(array $service): array
    {
        return array(
            'status' => (int) (!empty($service['overideautosuspend'])),
            'date' => self::normalizeOverrideDate(isset($service['overidesuspenduntil']) ? $service['overidesuspenduntil'] : null),
        );
    }

    public static function overrideEquals(array $a, array $b): bool
    {
        return (int) $a['status'] === (int) $b['status']
            && self::normalizeOverrideDate($a['date']) === self::normalizeOverrideDate($b['date']);
    }

    /** Override enabled with no expiry date. */
    public static function isIndefinite(array $override): bool
    {
        return (int) $override['status'] === 1
            && self::normalizeOverrideDate($override['date']) === self::INDEFINITE;
    }

    /* ------------------------------------------------------------------ */
    /* Invoice rules                                                       */
    /* ------------------------------------------------------------------ */

    /** Statuses for which an invoice is closed and the module must clean up. */
    public static function isClosedStatus($status): bool
    {
        return in_array($status, array('Paid', 'Cancelled', 'Refunded'), true);
    }

    /** A reminder pause may only be started on an unpaid invoice with a balance. */
    public static function canPause($status, $balance): bool
    {
        return $status === 'Unpaid' && (float) $balance > 0.0;
    }

    /**
     * Informational warnings shown before releasing hosting protection.
     * Returns message keys; never claims that suspension *will* happen.
     *
     * @param array  $service  normalised service (domainstatus, nextduedate)
     * @param array  $settings WHMCS automation settings (may be empty)
     */
    public static function releaseWarnings(array $service, array $settings, string $today): array
    {
        $warnings = array();
        if (!isset($service['domainstatus']) || $service['domainstatus'] !== 'Active') {
            return $warnings;
        }
        $due = self::parseDate(isset($service['nextduedate']) ? (string) $service['nextduedate'] : '');
        if ($due === null || $due >= $today) {
            return $warnings;
        }
        $overdueDays = self::daysBetween($due, $today);
        $warnings[] = 'warn.service_overdue';

        if (empty($settings)) {
            $warnings[] = 'warn.settings_unavailable';
            return $warnings;
        }
        $suspendOn = isset($settings['AutoSuspension']) && $settings['AutoSuspension'] === 'on';
        $suspendDays = isset($settings['AutoSuspensionDays']) ? (int) $settings['AutoSuspensionDays'] : 0;
        $terminateOn = isset($settings['AutoTermination']) && $settings['AutoTermination'] === 'on';
        $terminateDays = isset($settings['AutoTerminationDays']) ? (int) $settings['AutoTerminationDays'] : 0;

        if ($suspendOn && $overdueDays >= $suspendDays) {
            $warnings[] = 'warn.suspension_possible';
        }
        if ($terminateOn && $overdueDays >= $terminateDays) {
            $warnings[] = 'warn.termination_possible';
        }
        return $warnings;
    }

    /* ------------------------------------------------------------------ */
    /* Dashboard list helpers (pure so they can be unit tested)            */
    /* ------------------------------------------------------------------ */

    public static function filters(): array
    {
        return array('all', 'paused', 'hosting', 'resumed', 'awaiting', 'completed', 'attention');
    }

    public static function rowNeedsAttention(array $row): bool
    {
        return !empty($row['needs_review'])
            || !empty($row['hosting_issue'])
            || (isset($row['email_status']) && $row['email_status'] === 'failed')
            || empty($row['invoice_found']);
    }

    public static function rowMatchesFilter(array $row, string $filter): bool
    {
        switch ($filter) {
            case 'paused':
                return $row['status'] === 'paused';
            case 'hosting':
                return (int) $row['hosting_active'] > 0;
            case 'resumed':
                return !empty($row['resumed_at']);
            case 'awaiting':
                return $row['status'] === 'resumed';
            case 'completed':
                return $row['status'] === 'completed';
            case 'attention':
                return self::rowNeedsAttention($row);
            case 'all':
            default:
                return true;
        }
    }

    public static function rowMatchesSearch(array $row, string $query): bool
    {
        $query = strtolower(trim($query));
        if ($query === '') {
            return true;
        }
        $haystack = strtolower(implode(' ', array(
            $row['invoice_id'],
            isset($row['invoice_label']) ? $row['invoice_label'] : '',
            isset($row['client_name']) ? $row['client_name'] : '',
            isset($row['reason']) ? $row['reason'] : '',
        )));
        return strpos($haystack, $query) !== false;
    }

    public static function sortRows(array $rows, string $key, string $dir): array
    {
        $numeric = array('invoice_id', 'total', 'paid', 'balance', 'days_paused', 'hosting_active');
        $allowed = array_merge($numeric, array('client_name', 'due_date', 'paused_at', 'status'));
        if (!in_array($key, $allowed, true)) {
            $key = 'invoice_id';
        }
        $mult = strtolower($dir) === 'asc' ? 1 : -1;
        $isNumeric = in_array($key, $numeric, true);
        usort($rows, function ($a, $b) use ($key, $mult, $isNumeric) {
            $av = isset($a[$key]) ? $a[$key] : '';
            $bv = isset($b[$key]) ? $b[$key] : '';
            if ($isNumeric) {
                $cmp = ((float) $av) <=> ((float) $bv);
            } else {
                $cmp = strcasecmp((string) $av, (string) $bv);
            }
            if ($cmp === 0) {
                $cmp = ((int) $a['invoice_id']) <=> ((int) $b['invoice_id']);
            }
            return $cmp * $mult;
        });
        return $rows;
    }

    public static function paginate(array $rows, int $page, int $perPage): array
    {
        $perPage = max(1, $perPage);
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        return array(
            'rows' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        );
    }

    /**
     * Dashboard summary. Monetary totals are grouped by currency and are
     * never summed across currencies.
     */
    public static function summarize(array $rows, int $protectedServices, int $stateIssues): array
    {
        $paused = 0;
        $awaiting = 0;
        $attention = 0;
        $byCurrency = array();
        foreach ($rows as $row) {
            if ($row['status'] === 'paused') {
                $paused++;
                if (!empty($row['invoice_found'])) {
                    $code = $row['currency_code'] !== '' ? $row['currency_code'] : '?';
                    if (!isset($byCurrency[$code])) {
                        $byCurrency[$code] = array(
                            'prefix' => $row['currency_prefix'],
                            'suffix' => $row['currency_suffix'],
                            'amount' => 0.0,
                        );
                    }
                    $byCurrency[$code]['amount'] += (float) $row['balance'];
                }
            }
            if ($row['status'] === 'resumed') {
                $awaiting++;
            }
            if (self::rowNeedsAttention($row) && $row['status'] !== 'completed') {
                $attention++;
            }
        }
        return array(
            'paused' => $paused,
            'balance_by_currency' => $byCurrency,
            'protected_services' => $protectedServices,
            'awaiting' => $awaiting,
            'attention' => $attention + $stateIssues,
        );
    }
}
