<?php
/** Pre-flight (own process): make sure the addon is activated, with WHMCS's cached hook list, before suites boot. */
require __DIR__ . '/boot.php';

$res = Fixtures::activateAddon();
echo 'activate: ', $res['status'] ?? 'n/a', "\n";
exit(($res['status'] ?? '') === 'success' ? 0 : 1);
