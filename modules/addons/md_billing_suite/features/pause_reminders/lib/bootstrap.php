<?php
/**
 * MD Pause Reminders - loads the module classes (no external autoloader needed).
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$mdPauseRemindersLib = __DIR__;
foreach (array(
    'Support', 'Lang', 'StoreInterface', 'GatewayInterface', 'Schema', 'CapsuleStore', 'WhmcsGateway',
    'AuditLogger', 'HostingProtectionManager', 'ReminderManager', 'Container', 'EmailGuard',
    'HookHandlers', 'View', 'AdminController',
) as $mdPauseRemindersClass) {
    require_once $mdPauseRemindersLib . '/' . $mdPauseRemindersClass . '.php';
}
unset($mdPauseRemindersLib, $mdPauseRemindersClass);
