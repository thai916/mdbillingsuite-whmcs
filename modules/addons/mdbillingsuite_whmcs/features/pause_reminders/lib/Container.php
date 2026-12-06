<?php
/**
 * MD Pause Reminders - minimal service locator for production wiring.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class Container
{
    private static $store;
    private static $gateway;
    private static $audit;
    private static $hosting;
    private static $reminders;

    public static function store(): StoreInterface
    {
        if (self::$store === null) {
            self::$store = new CapsuleStore();
        }
        return self::$store;
    }

    public static function gateway(): GatewayInterface
    {
        if (self::$gateway === null) {
            self::$gateway = new WhmcsGateway();
        }
        return self::$gateway;
    }

    public static function audit(): AuditLogger
    {
        if (self::$audit === null) {
            self::$audit = new AuditLogger(self::store(), self::gateway());
        }
        return self::$audit;
    }

    public static function hosting(): HostingProtectionManager
    {
        if (self::$hosting === null) {
            self::$hosting = new HostingProtectionManager(self::store(), self::gateway(), self::audit());
        }
        return self::$hosting;
    }

    public static function reminders(): ReminderManager
    {
        if (self::$reminders === null) {
            self::$reminders = new ReminderManager(
                self::store(),
                self::gateway(),
                self::hosting(),
                self::audit(),
                WhmcsGateway::hostingProtectionEnabled()
            );
        }
        return self::$reminders;
    }
}
