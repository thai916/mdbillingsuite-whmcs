<?php
/**
 * MD Pause Reminders - tiny PHP template renderer.
 *
 * Templates live in /templates and are plain PHP files that escape every
 * dynamic value with $h(). Template names are restricted to a fixed list.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class View
{
    private static $allowed = array('layout', 'dashboard', 'invoice', 'resume', 'history', 'hosting');

    public static function render(string $template, array $data = array()): string
    {
        if (!in_array($template, self::$allowed, true)) {
            throw new \InvalidArgumentException('Unknown template');
        }
        $data['h'] = function ($value) {
            return Support::h($value);
        };
        $data['t'] = function ($key, array $params = array()) {
            return Lang::t($key, $params);
        };
        $data['money'] = function ($amount, $prefix = '', $suffix = '') {
            return Support::money($amount, $prefix, $suffix);
        };
        return self::capture(dirname(__DIR__) . '/templates/' . $template . '.php', $data);
    }

    private static function capture(string $file, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }
}
