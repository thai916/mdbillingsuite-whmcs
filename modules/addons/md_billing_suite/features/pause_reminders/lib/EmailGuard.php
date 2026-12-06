<?php
/**
 * MD Pause Reminders - EmailPreSend suppression logic.
 *
 * A message is aborted only when ALL of these hold:
 *   1. messagename is an exact (case-sensitive) match of the allowlist
 *      (the four standard payment reminder templates plus configured extras);
 *   2. a template with that exact name exists with type "invoice";
 *   3. relid is a positive integer with an active reminder pause row.
 *
 * Nothing is matched by subject, keyword or client id. On any internal failure
 * the email is sent normally (fail open) and a diagnostic is logged once per
 * request.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class EmailGuard
{
    private static $typeCache = array();
    private static $extraCache = null;
    private static $failureLogged = false;

    /**
     * Pure decision function (unit tested).
     *
     * @param callable $isInvoiceTemplate fn(string $name): bool
     * @param callable $isPaused          fn(int $invoiceId): bool
     */
    public static function decide($messageName, $relid, array $extra, callable $isInvoiceTemplate, callable $isPaused): bool
    {
        if (!is_string($messageName)) {
            return false;
        }
        $relid = (int) $relid;
        if ($relid <= 0) {
            return false;
        }
        if (!Support::templateMatches($messageName, $extra)) {
            return false;
        }
        if (!$isInvoiceTemplate($messageName)) {
            return false;
        }
        return (bool) $isPaused($relid);
    }

    /** EmailPreSend hook entry point. Returns the hook response array. */
    public static function handle(array $vars): array
    {
        try {
            $name = isset($vars['messagename']) ? $vars['messagename'] : '';
            $relid = isset($vars['relid']) ? $vars['relid'] : 0;
            if (!is_string($name) || $name === '') {
                return array();
            }
            // Common case (any other email): no database access for built-in names;
            // one cached lookup otherwise for the optional extra names.
            $extra = Support::isBuiltInTemplate($name) ? array() : self::extraTemplates();
            if (!Support::templateMatches($name, $extra)) {
                return array();
            }
            $abort = self::decide(
                $name,
                $relid,
                $extra,
                function ($template) {
                    return self::isInvoiceTemplate($template);
                },
                function ($invoiceId) {
                    return Capsule::table(Schema::T_RECORDS)
                        ->where('invoice_id', $invoiceId)
                        ->where('reminders_paused', 1)
                        ->exists();
                }
            );
            if ($abort) {
                self::recordSuppression((int) $relid, $name);
                return array('abortsend' => true);
            }
        } catch (\Throwable $e) {
            self::logFailureOnce($e);
        }
        return array();
    }

    private static function extraTemplates(): array
    {
        if (self::$extraCache === null) {
            self::$extraCache = Support::parseTemplateList(WhmcsGateway::moduleSetting('extra_templates', ''));
        }
        return self::$extraCache;
    }

    private static function isInvoiceTemplate(string $name): bool
    {
        if (!array_key_exists($name, self::$typeCache)) {
            self::$typeCache[$name] = Capsule::table('tblemailtemplates')
                ->where('name', $name)
                ->where('type', 'invoice')
                ->exists();
        }
        return self::$typeCache[$name];
    }

    private static function recordSuppression(int $invoiceId, string $template): void
    {
        try {
            Container::audit()->eventOncePerDay($invoiceId, 'reminder_suppressed', $template);
        } catch (\Throwable $e) {
            // Suppression must still happen even if logging fails.
        }
    }

    private static function logFailureOnce(\Throwable $e): void
    {
        if (self::$failureLogged) {
            return;
        }
        self::$failureLogged = true;
        if (function_exists('logActivity')) {
            logActivity('MD Pause Reminders: reminder suppression check failed, email was sent normally - '
                . Support::truncate($e->getMessage(), 200));
        }
    }
}
