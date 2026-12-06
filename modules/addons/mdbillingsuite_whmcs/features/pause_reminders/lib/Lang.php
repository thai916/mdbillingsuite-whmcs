<?php
/**
 * MD Pause Reminders - tiny translation helper.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class Lang
{
    private static $strings = null;

    private static function load()
    {
        if (self::$strings !== null) {
            return;
        }
        $_ADDONLANG = array();
        $file = dirname(__DIR__) . '/lang/english.php';
        if (is_file($file)) {
            include $file;
        }
        self::$strings = is_array($_ADDONLANG) ? $_ADDONLANG : array();
    }

    /** Translate a key; {name} placeholders are replaced from $params. */
    public static function t(string $key, array $params = array()): string
    {
        self::load();
        $text = isset(self::$strings[$key]) ? self::$strings[$key] : $key;
        foreach ($params as $name => $value) {
            if (is_scalar($value) || $value === null) {
                $text = str_replace('{' . $name . '}', (string) $value, $text);
            }
        }
        return $text;
    }

    public static function has(string $key): bool
    {
        self::load();
        return isset(self::$strings[$key]);
    }

    public static function all(): array
    {
        self::load();
        return self::$strings;
    }
}
