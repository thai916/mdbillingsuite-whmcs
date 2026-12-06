<?php
/**
 * MD Billing Suite - detection of the standalone predecessor addons (single-owner guarantee)
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
/**
 * The standalone addons (md_quickpay, pause_reminders) share table names with this suite. Only one
 * code base may process a feature at a time. A legacy addon counts as *active* when WHMCS has
 * settings rows for it AND its files have not been replaced by the retirement stubs (which carry
 * the marker MDBS_RETIRED). While a legacy addon is active the suite refuses to run that feature.
 */
final class Legacy
{
    const MAP = array('quick_pay' => 'md_quickpay', 'pause_reminders' => 'pause_reminders');
    const MARKER = 'MDBS_RETIRED';
    private static $cache = array();

    public static function flush(): void
    {
        self::$cache = array();
    }

    private static function addonsDir(): string
    {
        if (defined('MDBS_TESTING') && defined('MDBS_LEGACY_DIR')) {
            return rtrim((string) constant('MDBS_LEGACY_DIR'), '/\\');
        }
        return dirname(MDBS_DIR);
    }

    public static function module(string $feature): string
    {
        return isset(self::MAP[$feature]) ? self::MAP[$feature] : '';
    }

    /** @return string|null human readable reason, or null when there is no conflict */
    public static function conflict(string $feature): ?string
    {
        if (array_key_exists($feature, self::$cache)) {
            return self::$cache[$feature];
        }
        $reason = null;
        $module = self::module($feature);
        if ($module !== '') {
            try {
                $registered = \WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', $module)->exists();
            } catch (\Throwable $e) {
                $registered = true; // cannot tell: fail closed
            }
            if ($registered) {
                $dir = self::addonsDir() . '/' . $module;
                foreach (array('hooks.php', $module . '.php') as $file) {
                    $path = $dir . '/' . $file;
                    if (!is_file($path)) {
                        continue;
                    }
                    $code = (string) @file_get_contents($path);
                    if (strpos($code, self::MARKER) === false) {
                        $reason = 'The standalone addon "' . $module . '" is still active. Deactivate it (Setup > Addon Modules) and retire its files (see docs/MIGRATION.md) before this feature can run.';
                        break;
                    }
                }
            }
        }
        return self::$cache[$feature] = $reason;
    }
}