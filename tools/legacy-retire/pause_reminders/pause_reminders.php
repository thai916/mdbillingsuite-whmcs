<?php
/**
 * MD Pause Reminders - RETIRED (MDBS_RETIRED). Replaced by MD Billing Suite for WHMCS, which owns this feature's data.
 * This stub exists so a leftover or re-uploaded copy of the standalone addon cannot process
 * payments, reminders or hosting protection a second time. See MD Billing Suite for WHMCS docs/MIGRATION.md.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */
// MDBS_RETIRED
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function pause_reminders_config()
{
    return array(
        'name' => 'MD Pause Reminders (retired - use MD Billing Suite for WHMCS)',
        'description' => 'Retired. Its data and features are now managed by MD Billing Suite for WHMCS. This entry only exists so it can be deactivated.',
        'version' => '0.1-retired',
        'author' => 'Yak Brains',
        'language' => 'english',
        'fields' => array(),
    );
}

function pause_reminders_activate()
{
    return array('status' => 'error', 'description' => 'MD Pause Reminders has been retired and cannot be activated again. Use MD Billing Suite for WHMCS (it owns the same data).');
}

function pause_reminders_deactivate()
{
    return array('status' => 'success', 'description' => 'Retired addon deactivated. Data is preserved and managed by MD Billing Suite for WHMCS.');
}

function pause_reminders_output($vars)
{
    echo '<div class="alert alert-warning">MD Pause Reminders has been retired. Use <a href="addonmodules.php?module=mdbillingsuite_whmcs">MD Billing Suite for WHMCS</a>.</div>';
}