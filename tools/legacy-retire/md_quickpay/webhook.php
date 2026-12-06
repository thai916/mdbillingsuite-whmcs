<?php
// MDBS_RETIRED: the standalone MD Quick Pay endpoint is retired; MD Billing Suite for WHMCS owns this feature.
http_response_code(410);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo 'Gone.';
