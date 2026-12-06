<?php
/** Runs in its own process while the module's FILES are removed and the addon is deactivated. */
chdir(getenv('MDQP_WHMCS_ROOT') ?: 'D:/Laragon/www/whmcs8');
require_once 'init.php';
echo 'WHMCS booted; module class loaded: ', class_exists('MdBillingSuite\QuickPay\\HookHandlers', false) ? 'YES (unexpected)' : 'no', "\n";
$r = localAPI('GetClients', ['limitnum' => 1]);
echo 'GetClients: ', $r['result'] ?? 'n/a', "\n";
$h = run_hook('EmailPreSend', ['messagename' => 'Invoice Created', 'relid' => 1, 'mergefields' => []]);
echo 'EmailPreSend responses: ', json_encode($h), "\n";
run_hook('AfterCronJob', []);
run_hook('DailyCronJob', []);
echo "cron hooks ran without error\n";
