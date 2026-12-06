<?php
/**
 * MD Billing Suite - loads the shared core (no Composer, no autoloader magic).
 * Feature code is loaded lazily and in isolation by Features::load().
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

if (!defined('MDBS_VERSION')) {
    define('MDBS_VERSION', '0.1.0');
}
if (!defined('MDBS_DIR')) {
    define('MDBS_DIR', dirname(__DIR__));
}

foreach (['Kv', 'Legacy', 'Obligations', 'Features', 'Access', 'Lifecycle', 'Hooks', 'AdminRouter'] as $mdbsCoreFile) {
    require_once __DIR__ . '/' . $mdbsCoreFile . '.php';
}
unset($mdbsCoreFile);