<?php
/**
 * MD Billing Suite - feature registry, states and failure isolation
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
/**
 * Two features, independently managed. States:
 *   disabled  - default after a clean install: no NEW operations; existing obligations keep being served.
 *   enabled   - normal operation.
 *   draining  - like disabled, set deliberately while winding a feature down.
 *   inactive  - fully off; only allowed when no obligations remain.
 * Feature code is loaded lazily; any Throwable (including ParseError) inside a feature is contained.
 */
final class Features
{
    const ALL = array('pause_reminders', 'quick_pay');
    const STATES = array('disabled', 'enabled', 'draining', 'inactive');
    const LABELS = array('pause_reminders' => 'Pause Reminders', 'quick_pay' => 'Quick Pay');

    private static $loaded = array();
    private static $failed = array();
    private static $logged = array();

    public static function reset(): void
    {
        self::$loaded = array();
        self::$failed = array();
        self::$logged = array();
        Kv::flush();
        Legacy::flush();
    }

    public static function state(string $feature): string
    {
        $v = Kv::get('state:' . $feature, 'disabled');
        return in_array($v, self::STATES, true) ? $v : 'disabled';
    }

    /** New operations (new pauses/protections, new payment links) are allowed. */
    public static function newOperationsAllowed(string $feature): bool
    {
        return self::state($feature) === 'enabled' && Legacy::conflict($feature) === null;
    }

    /** Hooks/endpoints/cron of the feature may run at all (obligations are served in every state but inactive). */
    public static function active(string $feature): bool
    {
        return in_array($feature, self::ALL, true) && self::state($feature) !== 'inactive' && Legacy::conflict($feature) === null;
    }

    public static function loadError(string $feature): ?string
    {
        return isset(self::$failed[$feature]) ? self::$failed[$feature] : null;
    }

    public static function load(string $feature): bool
    {
        if (isset(self::$loaded[$feature])) {
            return true;
        }
        if (isset(self::$failed[$feature])) {
            return false;
        }
        try {
            if ($feature === 'quick_pay') {
                require_once MDBS_DIR . '/features/quick_pay/lib/bootstrap.php';
            } elseif ($feature === 'pause_reminders') {
                require_once MDBS_DIR . '/features/pause_reminders/lib/bootstrap.php';
                \MdBillingSuite\PauseReminders\Support::setNewOperationsAllowed(self::newOperationsAllowed($feature));
            } else {
                return false;
            }
        } catch (\Throwable $e) {
            self::$failed[$feature] = get_class($e) . ': ' . $e->getMessage();
            self::report($feature, 'could not be loaded - ' . self::$failed[$feature]);
            return false;
        }
        self::$loaded[$feature] = true;
        return true;
    }

    /**
     * Run feature code in isolation. Returns $default when the feature is inactive, blocked by a
     * legacy addon, cannot be loaded, or throws. Never rethrows.
     */
    public static function run(string $feature, callable $fn, $default = null)
    {
        try {
            if (!self::active($feature) || !self::load($feature)) {
                return $default;
            }
            return $fn();
        } catch (\Throwable $e) {
            self::report($feature, 'failed - ' . get_class($e) . ': ' . $e->getMessage());
            return $default;
        }
    }

    private static function report(string $feature, string $what): void
    {
        $key = $feature . '|' . substr($what, 0, 80);
        if (isset(self::$logged[$key])) {
            return;
        }
        self::$logged[$key] = true;
        if (function_exists('logActivity')) {
            logActivity('MD Billing Suite: ' . (isset(self::LABELS[$feature]) ? self::LABELS[$feature] : $feature) . ' ' . substr($what, 0, 300));
        }
    }

    /** @return array [bool ok, string message] */
    public static function setState(string $feature, string $to, int $adminId = 0): array
    {
        if (!in_array($feature, self::ALL, true) || !in_array($to, self::STATES, true)) {
            return array(false, 'Unknown feature or state.');
        }
        $from = self::state($feature);
        if ($from === $to && !($to === 'enabled' && Legacy::conflict($feature) !== null)) {
            return array(true, 'No change.');
        }
        if ($to === 'enabled') {
            $conflict = Legacy::conflict($feature);
            if ($conflict !== null) {
                return array(false, $conflict);
            }
            if ($feature === 'quick_pay' && (!extension_loaded('curl') || !extension_loaded('openssl'))) {
                return array(false, 'Quick Pay needs the PHP curl and openssl extensions.');
            }
        }
        if ($to === 'inactive') {
            $n = Obligations::blocking($feature);
            if ($n > 0) {
                return array(false, 'Cannot make ' . self::LABELS[$feature] . ' inactive: ' . $n . ' outstanding obligation(s). Use draining and resolve them first.');
            }
        }
        Kv::set('state:' . $feature, $to);
        if (function_exists('logActivity')) {
            logActivity('MD Billing Suite: ' . self::LABELS[$feature] . ' state ' . $from . ' -> ' . $to . ($adminId > 0 ? ' by admin #' . $adminId : ''));
        }
        return array(true, self::LABELS[$feature] . ' is now ' . $to . '.');
    }
}