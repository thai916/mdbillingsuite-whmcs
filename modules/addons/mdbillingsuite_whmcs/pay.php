<?php
/**
 * MD Billing Suite (Quick Pay) - guest payment page. GET shows a confirmation page; POST (CSRF-protected) creates/reuses the Razorpay link.
 * Refuses to run (503) while Quick Pay is inactive or a standalone legacy addon owns the feature.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

// Anything PHP/WHMCS prints while booting must not reach the visitor (headers/redirects would fail).
$mdbsBufferLevel = ob_get_level();
ob_start();
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/core/bootstrap.php';
@ini_set('display_errors', '0');
while (ob_get_level() > $mdbsBufferLevel) {
    ob_end_clean();
}
unset($mdbsBufferLevel);

if (!MdBillingSuite\Core\Features::active('quick_pay') || !MdBillingSuite\Core\Features::load('quick_pay')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'Service unavailable.';
    exit;
}

MdBillingSuite\QuickPay\PayEndpoint::handle();