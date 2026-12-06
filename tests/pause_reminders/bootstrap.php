<?php
/**
 * Test bootstrap: loads the module logic WITHOUT WHMCS or a database.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

// Any PHP notice/warning/deprecation fails the test that triggered it.
set_error_handler(function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

if (!defined('WHMCS')) {
    define('WHMCS', true);
}

define('MD_MODULE_DIR', dirname(__DIR__, 2) . '/modules/addons/mdbillingsuite_whmcs/features/pause_reminders');

foreach (array(
    'Support', 'Lang', 'StoreInterface', 'GatewayInterface', 'AuditLogger',
    'HostingProtectionManager', 'ReminderManager', 'EmailGuard', 'View', 'AdminController',
) as $class) {
    require_once MD_MODULE_DIR . '/lib/' . $class . '.php';
}

require_once __DIR__ . '/support/TestCase.php';
require_once __DIR__ . '/support/ArrayStore.php';
require_once __DIR__ . '/support/FakeGateway.php';
require_once __DIR__ . '/support/Fixture.php';
