<?php
/** Worker process for the concurrency test: argv = action serviceId invoiceId clientId startAtMicrotime */
require __DIR__ . '/boot.php';
[, $action, $sid, $inv, $client, $startAt] = $argv;
while (microtime(true) < (float) $startAt) {
    usleep(500);
}
$h = \MdBillingSuite\PauseReminders\Container::hosting();
$r = $action === 'protect' ? $h->protect((int) $inv, (int) $sid, (int) $client, 1) : $h->release((int) $inv, (int) $sid, 1, 'concurrency');
echo json_encode(['ok' => $r['ok'], 'code' => $r['code']]);