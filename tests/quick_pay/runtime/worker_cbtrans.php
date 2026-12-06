<?php
/**
 * Shows what WHMCS's own checkCbTransID() (used by the official Razorpay webhook before it records a
 * payment) does when a transaction id already exists. argv = transactionId
 * Prints CONTINUED only if WHMCS did NOT stop the script.
 */
require __DIR__ . '/boot.php';

checkCbTransID($argv[1]);
echo "CONTINUED\n";
