<?php
/**
 * MD Billing Suite - hook registrations (loaded by WHMCS for the activated addon).
 * Each WHMCS hook is registered exactly once here and dispatched to the features in isolation.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/core/bootstrap.php';

use MdBillingSuite\Core\Hooks;

add_hook('EmailPreSend', 1, function ($vars) {
    return Hooks::emailPreSend($vars);
});
add_hook('EmailTplMergeFields', 1, function ($vars) {
    return Hooks::emailTplMergeFields($vars);
});
add_hook('InvoicePaid', 1, function ($vars) {
    Hooks::invoiceClosed($vars, 'paid');
});
add_hook('InvoiceCancelled', 1, function ($vars) {
    Hooks::invoiceClosed($vars, 'cancelled');
});
add_hook('InvoiceRefunded', 1, function ($vars) {
    Hooks::invoiceClosed($vars, 'refunded');
});
add_hook('InvoiceUnpaid', 1, function ($vars) {
    Hooks::invoiceUnpaid($vars);
});
add_hook('InvoiceSplit', 1, function ($vars) {
    Hooks::invoiceSplit($vars);
});
add_hook('InvoiceChangeGateway', 1, function ($vars) {
    Hooks::invoiceGatewayChanged($vars);
});
add_hook('UpdateInvoiceTotal', 1, function ($vars) {
    Hooks::invoiceAmountMaybeChanged($vars);
});
add_hook('AddInvoiceLateFee', 1, function ($vars) {
    Hooks::invoiceAmountMaybeChanged($vars);
});
add_hook('AddInvoicePayment', 1, function ($vars) {
    Hooks::invoiceAmountMaybeChanged($vars);
});
add_hook('AfterCronJob', 1, function ($vars) {
    Hooks::afterCron();
});
add_hook('DailyCronJob', 1, function ($vars) {
    Hooks::dailyCron();
});
add_hook('AdminInvoicesControlsOutput', 1, function ($vars) {
    return Hooks::adminInvoicesControls($vars);
});
add_hook('AdminAreaFooterOutput', 1, function ($vars) {
    return Hooks::adminFooter($vars);
});