<?php
/**
 * MD Billing Suite - Invoice, Payment & Billing Automation for WHMCS.
 * Two independently managed features: Pause Reminders and Quick Pay (Razorpay guest payments).
 * Developed by Yak Brains for Monlam Designs. Development Preview.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/core/bootstrap.php';

use MdBillingSuite\Core\AdminRouter;
use MdBillingSuite\Core\Lifecycle;

function mdbillingsuite_whmcs_config()
{
    return array(
        'name' => 'MD Billing Suite for WHMCS',
        'description' => 'Invoice, Payment & Billing Automation for WHMCS: Pause Reminders and Quick Pay (Razorpay guest payment links). <strong>Development Preview.</strong>',
        'version' => MDBS_VERSION,
        'author' => 'Yak Brains',
        'language' => 'english',
        'fields' => array(
            // Feature on/off/draining/inactive states are managed on the suite's Settings page (they survive deactivation).
            'enable_hosting_protection' => array(
                'FriendlyName' => 'Pause Reminders: enable hosting protection (EXPERIMENTAL)',
                'Type' => 'yesno',
                'Description' => 'Allows selected hosting services to be protected from automatic suspension through the native Override Auto-Suspend setting. Untested on a live production install - leave off in production.',
            ),
            'extra_templates' => array(
                'FriendlyName' => 'Pause Reminders: additional reminder email templates',
                'Type' => 'textarea',
                'Rows' => '3',
                'Cols' => '40',
                'Description' => 'Optional. One exact template name per line. Only templates of type "invoice" are honoured. The four standard reminder templates are always included.',
            ),
            'age_days' => array(
                'FriendlyName' => 'Pause Reminders: long-pause indicator (days)',
                'Type' => 'text',
                'Size' => '5',
                'Default' => '45',
                'Description' => 'Informational marker for invoices paused longer than this. Nothing is changed automatically.',
            ),
            'expiry_days' => array(
                'FriendlyName' => 'Quick Pay: Razorpay link validity (days)',
                'Type' => 'dropdown',
                'Options' => '7,14,30,45,60',
                'Default' => '30',
                'Description' => 'The permanent payment URL never expires; this only limits each underlying Razorpay link.',
            ),
            'allow_test_keys' => array(
                'FriendlyName' => 'Quick Pay: allow Razorpay TEST keys',
                'Type' => 'yesno',
                'Description' => 'Leave OFF in production. When off, links are never created with rzp_test_ keys.',
            ),
            'apply_test_payments' => array(
                'FriendlyName' => 'Quick Pay: apply test payments to invoices',
                'Type' => 'yesno',
                'Description' => '<strong>Sandbox installs only.</strong> When off, test-mode payments are recorded in the ledger but never touch WHMCS accounting.',
            ),
            'ip_source' => array(
                'FriendlyName' => 'Quick Pay: visitor IP source (rate limiting)',
                'Type' => 'dropdown',
                'Options' => 'remote_addr,cf-connecting-ip,x-forwarded-for',
                'Default' => 'remote_addr',
                'Description' => 'Leave as remote_addr unless the site is behind a trusted proxy/CDN.',
            ),
            'allow_insecure_http' => array(
                'FriendlyName' => 'Quick Pay: allow http:// System URL',
                'Type' => 'yesno',
                'Description' => 'Development only. Production payment URLs must be HTTPS.',
            ),
        ),
    );
}

function mdbillingsuite_whmcs_activate()
{
    return Lifecycle::activate();
}

function mdbillingsuite_whmcs_deactivate()
{
    return Lifecycle::deactivate();
}

function mdbillingsuite_whmcs_upgrade($vars)
{
    Lifecycle::upgrade((array) $vars);
}

function mdbillingsuite_whmcs_output($vars)
{
    echo AdminRouter::render((array) $vars);
}
