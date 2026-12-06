<?php
/**
 * MD Quick Pay — loads the module's classes (no Composer, no autoloader magic).
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

if (!defined('MDBS_QP_LIB')) {
    define('MDBS_QP_LIB', true);
}
if (!defined('MDBS_VERSION')) {
    define('MDBS_VERSION', '0.1.0');
}

foreach ([
    'Money', 'Security', 'Decision', 'Razorpay', 'Support', 'Settings', 'Invoices',
    'Links', 'Payments', 'Cron', 'HookHandlers', 'Endpoints', 'AdminUi',
] as $mdqpFile) {
    require_once __DIR__ . '/' . $mdqpFile . '.php';
}
unset($mdqpFile);
