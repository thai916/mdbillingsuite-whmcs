<?php
// MDBS_RETIRED: the standalone MD Billing Suite (pre-release identifier md_billing_suite) endpoint is retired; MD Billing Suite for WHMCS owns its features.
http_response_code(410);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo 'Gone.';
